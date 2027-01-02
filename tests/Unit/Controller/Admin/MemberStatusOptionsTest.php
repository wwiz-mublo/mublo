<?php

namespace Tests\Unit\Controller\Admin;

use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Controller\Admin\MemberController;
use Mublo\Core\Result\Result;
use Mublo\Entity\Member\Member;
use Mublo\Enum\Member\MemberStatus;
use Mublo\Helper\List\ListColumnBuilder;
use Mublo\Helper\List\ListRenderHelper;
use Mublo\Service\Auth\AuthService;
use Mublo\Service\Balance\BalanceManager;
use Mublo\Service\Domain\DomainService;
use Mublo\Service\Member\MemberAdminService;
use Mublo\Service\Member\MemberFieldService;
use Mublo\Service\Member\MemberLevelService;
use Mublo\Service\Member\MemberService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 관리자 회원 화면이 회원의 실제 상태를 보여 주는지 고정한다.
 * 선택지에 없는 상태(탈퇴·휴면·승인 대기)는 브라우저가 첫 항목인 '활성' 으로 보여 준다.
 */
class MemberStatusOptionsTest extends TestCase
{
    /** @var array<string, mixed> MemberAdminService::update 로 넘어간 값 */
    private array $saved = [];

    public static function statuses(): array
    {
        return array_map(static fn(MemberStatus $s) => [$s], MemberStatus::cases());
    }

    #[DataProvider('statuses')]
    public function testListShowsEveryStatus(MemberStatus $status): void
    {
        $html = $this->renderList($status);

        $this->assertMatchesRegularExpression(
            '/<option value="' . $status->value . '" selected [^>]*>' . $status->label() . '</u', $html);
    }

    public function testWithdrawnRowIsLockedAndOthersAreNot(): void
    {
        $this->assertMatchesRegularExpression('/<select name="status\[7\]"[^>]* disabled>/', $this->renderList(MemberStatus::WITHDRAWN));
        $this->assertMatchesRegularExpression('/<select name="level_value\[7\]"[^>]* disabled>/', $this->renderList(MemberStatus::WITHDRAWN));
        $this->assertDoesNotMatchRegularExpression('/<select name="status\[7\]"[^>]* disabled>/', $this->renderList(MemberStatus::DORMANT));
    }

    #[DataProvider('statuses')]
    public function testEditFormShowsCurrentStatus(MemberStatus $status): void
    {
        $data = $this->controller($status)->edit(['id' => '7'], $this->context())->getViewData();

        $this->assertSame($status->label(), $data['statusOptions'][$status->value] ?? null);
        $this->assertSame($status === MemberStatus::WITHDRAWN, $data['isWithdrawn']);
    }

    /** 승인 대기 회원의 다른 정보를 저장해도 기본값 active 로 바뀌지 않는다. */
    public function testSavingPendingMemberDoesNotApprove(): void
    {
        $this->controller(MemberStatus::PENDING)->update(['id' => '7'], $this->context([
            'formData' => ['member_id' => '7', 'level_value' => '1', 'status' => 'pending'],
        ]));

        $this->assertSame('pending', $this->saved['status']);
    }

    private function renderList(MemberStatus $status): string
    {
        $member = ['member_id' => 7, 'domain_id' => 1, 'origin_domain_id' => 1, 'user_id' => 'u', 'status' => $status->value, 'level_value' => 1, 'point' => 0];
        $data = $this->controller($status)->index([], $this->context())->getViewData();
        $view = new class {
            public ListRenderHelper $listRenderHelper;
            public array $columns = [];

            public function __construct()
            {
                $this->listRenderHelper = new ListRenderHelper();
            }

            public function columns(): ListColumnBuilder
            {
                return new ListColumnBuilder();
            }

            public function run(array $data): array
            {
                extract($data);
                // 화면 파일의 컬럼 정의(첫 PHP 블록)만 실행한다
                $source = (string) file_get_contents(dirname(__DIR__, 4) . '/views/Admin/Member/Index.php');
                eval(substr($source, 5, strpos($source, '?>') - 5));

                return $columns;
            }
        };
        $columns = array_values(array_filter($view->run(['members' => [$member]] + $data),
            static fn(array $c) => in_array($c['key'], ['status', 'level_value'], true)));
        $render = new \ReflectionMethod(ListRenderHelper::class, 'renderSelect');

        return implode('', array_map(fn(array $c) => $render->invoke($view->listRenderHelper, $member, $c), $columns));
    }

    private function controller(MemberStatus $status): MemberController
    {
        $member = $this->createMock(Member::class);
        $member->method('getMemberId')->willReturn(7);
        $member->method('getDomainId')->willReturn(1);
        $member->method('getStatus')->willReturn($status);
        $member->method('isWithdrawn')->willReturn($status === MemberStatus::WITHDRAWN);
        $member->method('toArray')->willReturn(['member_id' => 7, 'status' => $status->value]);
        $members = $this->createMock(MemberService::class);
        $members->method('findById')->willReturn($member);
        $admin = $this->createMock(MemberAdminService::class);
        $admin->method('getListWithFields')->willReturn(Result::success('', ['members' => [], 'listFields' => [], 'pagination' => []])->toArray());
        $admin->method('update')->willReturnCallback(function (int $id, array $data): Result {
            $this->saved = $data;
            return Result::success('ok');
        });
        $auth = $this->createMock(AuthService::class);
        $auth->method('user')->willReturn(['member_id' => 5, 'is_super' => true]);
        $levels = $this->createMock(MemberLevelService::class);
        $levels->method('getOptionsForSelect')->willReturn([1 => '일반']);
        $admin->method('normalizeSort')->willReturn(['member_id', 'DESC']);

        return new MemberController($members, $admin, $this->createMock(MemberFieldService::class), $levels, $auth,
            $this->createMock(BalanceManager::class), $this->createMock(DomainService::class));
    }

    private function context(array $post = []): Context
    {
        $request = $this->createMock(Request::class);
        $request->method('input')->willReturnCallback(static fn(string $key) => $post[$key] ?? null);
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getDomainId')->willReturn(1);

        return $context;
    }
}
