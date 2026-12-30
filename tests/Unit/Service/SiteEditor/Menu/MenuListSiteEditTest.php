<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Menu;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Infrastructure\Code\CodeGenerator;
use Mublo\Repository\Menu\MenuItemRepository;
use Mublo\Repository\Menu\MenuTreeRepository;
use Mublo\Service\Menu\MenuReadOverlay;
use Mublo\Service\Menu\MenuService;
use Mublo\Service\SiteEditor\Menu\MenuListOperationHandler;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** menu_list.update — 푸터·유틸리티 메뉴 목록을 엔진과 실제 트랜잭션(SQLite)으로 확인한다. */
final class MenuListSiteEditTest extends TestCase
{
    private const DOMAIN = 7;

    private SiteEditHarness $site;
    private SiteEditActor $operator;
    /** @var array<string, array{item_id:int,menu_code:string,node_id:int}> */
    private array $m = [];

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
        $this->operator = SiteEditActor::admin(3, false);
        $this->m['home'] = $this->site->menus->seed(self::DOMAIN, '홈', null, ['url' => '/', 'show_in_footer' => 1, 'footer_order' => 1]);
        $this->m['terms'] = $this->site->menus->seed(self::DOMAIN, '이용약관', null, ['url' => '/terms', 'is_system' => 1, 'show_in_footer' => 1, 'footer_order' => 2]);
        $this->m['privacy'] = $this->site->menus->seed(self::DOMAIN, '개인정보처리방침', null, ['url' => '/privacy', 'show_in_footer' => 1, 'footer_order' => 3]);
        $this->m['notice'] = $this->site->menus->seed(self::DOMAIN, '공지사항', null, ['url' => '/notice']);
        $this->m['login'] = $this->site->menus->seed(self::DOMAIN, '로그인', null, ['url' => '/login', 'visibility' => 'guest', 'pair_code' => 'auth']);
        $this->m['logout'] = $this->site->menus->seed(self::DOMAIN, '로그아웃', null, ['url' => '/logout', 'visibility' => 'member', 'pair_code' => 'auth']);
    }

    public function testRemovesAnItemFromTheFooterOnlyAndRestoresIt(): void
    {
        $tree = $this->site->menus->outline(self::DOMAIN);

        $id = $this->applied([$this->op('op_01', 'footer', [$this->id('terms'), $this->id('privacy')])]);

        $this->assertSame(['이용약관', '개인정보처리방침'], $this->labels('footer'));
        $this->assertSame($tree, $this->site->menus->outline(self::DOMAIN), '메인 메뉴는 그대로');
        $changed = array_column($this->site->db->select('SELECT resource_id FROM site_change_set_resources WHERE change_set_id = ? AND resource_type = ?', [$id, 'menu']), 'resource_id');
        $this->assertSame(['menu:' . $this->m['home']['menu_code']], $changed, '자리가 그대로인 항목은 바꾸지 않는다');

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);
        $this->assertSame(['홈', '이용약관', '개인정보처리방침'], $this->labels('footer'));
    }

    public function testAddsNewAndReferencedItemsInOrderAndRestoresThem(): void
    {
        $id = $this->applied([
            SiteEditHarness::op('op_01', 'menu.add', ['parent' => null], ['label' => '이벤트', 'url' => '/event']),
            $this->op('op_02', 'footer', [
                $this->id('privacy'), ['$ref' => 'op_01.result.item_id'], ['label' => '블로그', 'url' => 'https://blog.example', 'target' => '_blank'], $this->id('terms'), $this->id('notice'),
            ]),
        ]);

        $this->assertSame(['개인정보처리방침', '이벤트', '블로그', '이용약관', '공지사항'], $this->labels('footer'));
        $this->assertNotContains('블로그', $this->site->menus->outline(self::DOMAIN), '새 항목은 메인 메뉴에 놓지 않는다');

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);
        $this->assertSame(['홈', '이용약관', '개인정보처리방침'], $this->labels('footer'));
        $this->assertNotContains('블로그', array_map(static fn ($i): string => $i->label, $this->site->menus->listItems(self::DOMAIN)));
    }

    public function testRestoresAnItemThatWasAlsoRenamed(): void
    {
        $id = $this->applied([
            SiteEditHarness::op('op_01', 'menu.update', ['menu' => $this->m['home']['node_id']], ['label' => '처음으로']),
            $this->op('op_02', 'footer', [$this->id('terms'), $this->id('privacy')]),
        ]);
        $this->assertContains('처음으로', $this->site->menus->outline(self::DOMAIN));

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);
        $this->assertSame(['홈', '이용약관', '개인정보처리방침'], $this->labels('footer'));
    }

    public function testPairedMenusGoTogether(): void
    {
        $this->applied([$this->op('op_01', 'utility', [$this->id('login'), $this->id('notice')])]);
        $this->assertSame(['로그인', '로그아웃', '공지사항'], $this->labels('utility'));

        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([$this->op('op_01', 'utility', [$this->id('logout')])]), $this->operator)['change_set_id'];
        $this->assertStringContainsString('로그인', $this->site->engine->preview(self::DOMAIN, $id, $this->operator)['warnings'][0]);

        $this->applied([$this->op('op_01', 'utility', [$this->id('notice')])]);
        $this->assertSame(['공지사항'], $this->labels('utility'));
    }

    public function testRejectsWrongInput(): void
    {
        $other = $this->site->menus->seed(8, '다른 사이트')['item_id'];
        foreach ([
            [SiteEditErrorCode::OPERATION_INVALID, $this->op('op_01', 'mypage', [])],
            [SiteEditErrorCode::OPERATION_INVALID, $this->op('op_01', 'footer', [$this->id('home'), $this->id('home')])],
            [SiteEditErrorCode::OPERATION_INVALID, $this->op('op_01', 'footer', [['label' => 'x', 'url' => 'javascript:alert(1)']])],
            [SiteEditErrorCode::OPERATION_INVALID, $this->op('op_01', 'footer', [['label' => 'x']])],
            [SiteEditErrorCode::TARGET_NOT_FOUND, $this->op('op_01', 'footer', [$other])],
        ] as [$code, $operation]) {
            SiteEditHarness::assertRejected($code, fn () => $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([$operation]), $this->operator));
        }
    }

    public function testRestoreIsRejectedWhenTheItemChangedAfterwards(): void
    {
        $id = $this->applied([$this->op('op_01', 'footer', [$this->id('terms'), $this->id('privacy')])]);
        $this->site->db->transaction(function (): void {
            $context = SiteMutationContext::create(self::DOMAIN, SiteMutationContext::SOURCE_ADMIN);
            $this->site->menus->updateMenu(self::DOMAIN, $this->id('home'), ['label' => '대문'], $context);
            $this->site->recorder->record($context);
        });

        SiteEditHarness::assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->site->engine->restore(self::DOMAIN, $id, $this->operator));
    }

    public function testPreviewKeepsTheSiteAndIsReadThroughTheOverlay(): void
    {
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            $this->op('op_01', 'footer', [$this->id('terms'), ['label' => '블로그', 'url' => '/blog']]),
        ]), $this->operator)['change_set_id'];
        $token = $this->site->engine->preview(self::DOMAIN, $id, $this->operator)['preview_token'];
        $this->assertSame(['홈', '이용약관', '개인정보처리방침'], $this->labels('footer'));

        $after = $this->site->engine->previewState(self::DOMAIN, $token)['state']['resources']['menu_list:footer']['after']['items'];
        $overlay = new MenuReadOverlay();
        $this->assertTrue($overlay->replaceList(self::DOMAIN, 'footer', $after)->isSuccess());
        $repository = $this->createMock(MenuItemRepository::class);
        $repository->expects($this->never())->method('findFooterMenus');
        $repository->expects($this->once())->method('findUtilityMenus')->willReturn([]);
        $service = new MenuService($repository, $this->createStub(MenuTreeRepository::class), $this->createStub(CodeGenerator::class), readOverlay: $overlay);

        $this->assertSame(['이용약관', '블로그'], array_column($service->getFooterMenus(self::DOMAIN), 'label'));
        $this->assertSame([], $service->getUtilityMenus(self::DOMAIN), '바꾸지 않은 목록은 운영 값');
    }

    public function testSnapshotAndPromptsCarryTheLists(): void
    {
        $this->applied([$this->op('op_01', 'utility', [$this->id('login'), $this->id('logout')])]);
        $snapshot = (new \Mublo\Service\SiteEditor\SiteSnapshotBuilder(
            $this->site->engine,
            $this->site->settings,
            $this->site->blocks,
            $this->createStub(\Mublo\Contract\Block\BlockPageQueryInterface::class),
            $this->site->menus,
            new \Mublo\Service\SiteEditor\Block\BlockColumnBuilder(SiteEditHarness::skins([]), SiteEditHarness::passThroughHtml()),
            new \Mublo\Core\Registry\ContractRegistry(),
            null,
            $this->site->frames,
            menuItems: $this->site->menus
        ))->build(self::DOMAIN, SiteEditActor::api());

        $this->assertSame([$this->id('home'), $this->id('terms'), $this->id('privacy')], $snapshot['menu_lists']['footer']);
        $this->assertSame([$this->id('login'), $this->id('logout')], $snapshot['menu_lists']['utility']);
        $this->assertSame('공지사항', $snapshot['menu_lists']['items'][5]['label'], '목록에 없는 항목은 뒤에 싣는다');
        $this->assertFalse($snapshot['menu_lists']['truncated']);
        $this->assertArrayHasKey('menu_list.update', $snapshot['tools']);

        $prompts = new \Mublo\Service\SiteEditor\Planner\SiteEditPromptBuilder();
        foreach (['', 'footer'] as $frame) {
            $prompt = $prompts->build($snapshot, '푸터 메뉴에서 홈 빼줘', 'screen:main', frame: $frame);
            $this->assertStringContainsString('menu_list.update', $prompt['system']);
            $this->assertStringContainsString('"menu_lists":{"footer":[' . $this->id('home'), $prompt['user']);
        }
    }

    /** @param list<mixed> $items @return array<string,mixed> */
    private function op(string $id, string $list, array $items): array
    {
        return SiteEditHarness::op($id, 'menu_list.update', ['list' => $list], ['items' => $items]);
    }

    /** @param list<array<string,mixed>> $operations */
    private function applied(array $operations): string
    {
        return $this->site->applied(self::DOMAIN, $operations, $this->operator);
    }

    private function id(string $name): int
    {
        return $this->m[$name]['item_id'];
    }

    /** @return list<string> */
    private function labels(string $list): array
    {
        return array_map(static fn ($i): string => $i->label, MenuListOperationHandler::lists($this->site->menus->listItems(self::DOMAIN))[$list]);
    }
}
