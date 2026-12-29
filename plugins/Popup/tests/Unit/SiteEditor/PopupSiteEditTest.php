<?php
declare(strict_types=1);

namespace Tests\Popup\Unit\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Entity\Domain\Domain;
use Mublo\Infrastructure\Database\Database;
use Mublo\Plugin\Popup\Repository\PopupConfigRepository;
use Mublo\Plugin\Popup\Repository\PopupRepository;
use Mublo\Plugin\Popup\Service\PopupService;
use Mublo\Plugin\Popup\SiteEditor\PopupPreviewOverlay;
use Mublo\Plugin\Popup\SiteEditor\PopupSiteEditHandler;
use Mublo\Plugin\Popup\SiteEditor\PopupSiteEditRestoreHandler;
use Mublo\Plugin\Popup\SiteEditor\PopupSiteEditSnapshot;
use Mublo\Service\Block\BlockColumnPayloadNormalizer;
use Mublo\Service\Block\BlockContentSanitizer;
use Mublo\Service\Block\BlockReadOverlay;
use Mublo\Service\Block\BlockSkinService;
use Mublo\Service\Board\BoardGroupReadOverlay;
use Mublo\Service\Board\BoardReadOverlay;
use Mublo\Service\Menu\MenuReadOverlay;
use Mublo\Service\Site\ThemeReadOverlay;
use Mublo\Service\SiteEditor\Preview\SitePreviewOverlayLoader;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditSqlite;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteMutationRecorder;

/** Popup 플러그인이 ContractRegistry 로 더한 사이트 편집 도구를 실제 PopupService·SQLite 로 확인한다. */
final class PopupSiteEditTest extends TestCase
{
    private const DOMAIN = 7;

    private Database $db;
    private PopupRepository $repository;
    private PopupPreviewOverlay $overlay;
    private PopupService $popups;
    private ContractRegistry $registry;
    private SiteEditHarness $site;
    private SiteEditActor $operator;
    private int $notice;

    protected function setUp(): void
    {
        $this->db = SiteEditSqlite::create();
        $this->db->execute("CREATE TABLE popups (
            popup_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, title TEXT NOT NULL DEFAULT '',
            html_content TEXT NULL, link_url TEXT NULL, link_target TEXT NOT NULL DEFAULT '_self', position TEXT NOT NULL DEFAULT 'center',
            width INTEGER NOT NULL DEFAULT 500, height INTEGER NOT NULL DEFAULT 0, display_device TEXT NOT NULL DEFAULT 'all',
            start_date TEXT NULL, end_date TEXT NULL, hide_duration INTEGER NOT NULL DEFAULT 24, sort_order INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NULL, updated_at TEXT NULL)");

        $this->repository = new PopupRepository($this->db);
        $this->overlay = new PopupPreviewOverlay($this->repository);
        $this->popups = new PopupService($this->repository, new PopupConfigRepository($this->db), new SqliteMutationRecorder($this->db), $this->overlay);

        $this->registry = new ContractRegistry();
        $this->registry->register(SiteEditorOperationHandlerInterface::class, 'popup', fn () => new PopupSiteEditHandler($this->popups, $this->repository));
        $this->registry->register(SiteEditorResourceRestoreHandlerInterface::class, 'popup', fn () => new PopupSiteEditRestoreHandler($this->popups, $this->repository));
        $this->registry->register(SiteEditorPreviewOverlayInterface::class, 'popup', fn () => $this->overlay);
        $this->site = new SiteEditHarness($this->registry, $this->db);
        $this->operator = SiteEditActor::admin(3, false);

        $this->notice = (int) $this->popups->create(self::DOMAIN, self::row(['title' => '설 연휴 배송 안내', 'html_content' => '<p>연휴 배송</p>', 'link_url' => '/notice']))->get('popup_id');
    }

    public function testCatalogAndAdminSavesAreRecorded(): void
    {
        $catalog = $this->site->engine->toolCatalog();
        $this->assertSame(['popup.add', 'popup.update'], array_slice(array_keys($catalog), -2));
        $this->assertArrayHasKey('popup.update', $this->site->engine->availableTools(self::DOMAIN, SiteEditActor::api()));

        $revision = fn (): int => (new SqliteMutationRecorder($this->db))->resourceRevisions(self::DOMAIN, ['popup:' . $this->notice])['popup:' . $this->notice]['revision'];
        $this->assertSame(1, $revision());
        $this->popups->updateOrder(self::DOMAIN, [['id' => $this->notice, 'order' => 0]]);
        $this->assertSame(1, $revision(), '순서가 그대로면 기록하지 않는다');
        $this->popups->updateOrder(self::DOMAIN, [['id' => $this->notice, 'order' => 3]]);
        $this->assertSame(2, $revision());
    }

    public function testAddAndUpdateThenRestore(): void
    {
        $before = $this->repository->findById(self::DOMAIN, $this->notice);
        $id = $this->previewed([
            SiteEditHarness::op('op_01', 'popup.add', [], [
                'title' => '봄 세일', 'content' => "봄맞이 20% 할인\n3월 한 달", 'link_url' => 'shop.example.com/sale',
                'link_target' => '_blank', 'position' => 'bottom-right', 'width' => 360, 'start_date' => '2027-03-01', 'end_date' => '2027-03-31',
            ]),
            SiteEditHarness::op('op_02', 'popup.update', ['popup' => $this->notice], ['end_date' => '2027-02-15', 'is_active' => false]),
        ]);

        $applied = $this->site->engine->apply(self::DOMAIN, $id, $this->operator);
        $sale = $this->repository->findById(self::DOMAIN, $applied['results']['op_01']['popup_id']);
        $this->assertSame(
            ['봄 세일', '<p>봄맞이 20% 할인<br>' . "\n" . '3월 한 달</p>', 'https://shop.example.com/sale', '_blank', 'bottom-right', 360, 0, 'all', '2027-03-01', '2027-03-31', 24, 1],
            [$sale['title'], $sale['html_content'], $sale['link_url'], $sale['link_target'], $sale['position'], (int) $sale['width'], (int) $sale['height'],
             $sale['display_device'], $sale['start_date'], $sale['end_date'], (int) $sale['hide_duration'], (int) $sale['is_active']],
            '빠진 값은 관리자 새 팝업과 같은 기본값'
        );
        $notice = $this->repository->findById(self::DOMAIN, $this->notice);
        $this->assertSame(['설 연휴 배송 안내', '<p>연휴 배송</p>', '/notice', '2027-02-15', 0], [$notice['title'], $notice['html_content'], $notice['link_url'], $notice['end_date'], (int) $notice['is_active']], '주지 않은 값은 그대로');

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);

        $this->assertNull($this->repository->findById(self::DOMAIN, $sale['popup_id']));
        $this->assertSame(PopupSiteEditHandler::pick($before), PopupSiteEditHandler::pick($this->repository->findById(self::DOMAIN, $this->notice)));
    }

    public function testContentIsSanitizedWithWarnings(): void
    {
        $applied = $this->site->engine->apply(self::DOMAIN, $this->previewed([
            SiteEditHarness::op('op_01', 'popup.add', [], [
                'title' => '이벤트',
                'content' => '<p onclick="x()">이벤트<script>alert(1)</script></p><img src="https://evil.test/a.png"><img src="/storage/banner.png"><iframe src="https://v.test"></iframe>',
            ]),
        ]), $this->operator);

        $html = $this->repository->findById(self::DOMAIN, $applied['results']['op_01']['popup_id'])['html_content'];
        foreach (['onclick', '<script', 'evil.test', 'iframe'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        $this->assertStringContainsString('/storage/banner.png', $html);
        $this->assertNotEmpty($applied['warnings']);
    }

    public function testRejectsBadInput(): void
    {
        $validate = fn (array $op) => fn () => $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([$op]), $this->operator);
        $add = static fn (array $input): array => SiteEditHarness::op('op_01', 'popup.add', [], $input + ['title' => '팝업', 'content' => '내용']);

        foreach ([
            ['title' => '<b>굵게</b>'],
            ['content' => '<script>x()</script>'],
            ['link_url' => 'javascript:alert(1)'],
            ['link_url' => '/a b'],
            ['position' => 'middle'],
            ['width' => 50],
            ['width' => '500'],
            ['start_date' => '2027-02-30'],
            ['start_date' => '2027-04-01', 'end_date' => '2027-03-01'],
            ['html_content' => '<p>x</p>'],
            ['is_active' => 1],
        ] as $input) {
            SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate($add($input)));
        }
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate(SiteEditHarness::op('op_01', 'popup.add', [], ['title' => '내용 없음'])));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate(SiteEditHarness::op('op_01', 'popup.update', ['popup' => $this->notice], [])));
        SiteEditHarness::assertRejected(SiteEditErrorCode::TARGET_NOT_FOUND, $validate(SiteEditHarness::op('op_01', 'popup.update', ['popup' => 999], ['title' => 'x'])));

        $this->popups->update(self::DOMAIN, $this->notice, self::row(['title' => '배송 안내', 'start_date' => '2027-02-01', 'end_date' => '2027-02-10']));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate(SiteEditHarness::op('op_01', 'popup.update', ['popup' => $this->notice], ['start_date' => '2027-03-01'])));
    }

    public function testRestoreRefusesWhenEditedPopupWasDeleted(): void
    {
        $id = $this->site->applied(self::DOMAIN, [
            SiteEditHarness::op('op_01', 'popup.update', ['popup' => $this->notice], ['title' => '새 제목']),
        ], $this->operator);
        $this->popups->delete(self::DOMAIN, $this->notice);

        SiteEditHarness::assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->site->engine->restore(self::DOMAIN, $id, $this->operator));
    }

    public function testSnapshotSummarisesPopups(): void
    {
        $snapshot = (new PopupSiteEditSnapshot($this->repository))->snapshot(self::DOMAIN);

        $this->assertSame([[
            'popup_id' => $this->notice, 'title' => '설 연휴 배송 안내', 'is_active' => true, 'start_date' => null, 'end_date' => null,
            'position' => 'center', 'display_device' => 'all', 'width' => 500, 'height' => 0, 'link_url' => '/notice', 'link_target' => '_self',
            'hide_duration' => 24, 'sort_order' => 0, 'has_image' => false, 'content_preview' => '연휴 배송',
        ]], $snapshot['popups']);
    }

    public function testPreviewOverlayFeedsTheFrontPopupList(): void
    {
        $id = $this->previewed([
            SiteEditHarness::op('op_01', 'popup.add', [], ['title' => '새 팝업', 'content' => '새 내용']),
            SiteEditHarness::op('op_02', 'popup.add', [], ['title' => '다음 달', 'content' => '나중', 'start_date' => '2999-01-01']),
            SiteEditHarness::op('op_03', 'popup.update', ['popup' => $this->notice], ['title' => '바뀐 안내']),
        ]);
        $token = $this->site->engine->preview(self::DOMAIN, $id, $this->operator)['preview_token'];
        $state = $this->site->engine->previewState(self::DOMAIN, $token)['state'];

        $loader = new SitePreviewOverlayLoader(
            new BlockReadOverlay(new BlockColumnPayloadNormalizer(new BlockContentSanitizer(), new BlockSkinService())),
            new MenuReadOverlay(),
            new ThemeReadOverlay(),
            new BoardReadOverlay(),
            new BoardGroupReadOverlay(),
            $this->site->blocks,
            $this->site->menus,
            $this->registry,
            static function (): void {
            }
        );
        $context = new Context(new Request('GET', '/popup/api/active'));
        $context->setDomainInfo(Domain::fromArray(['domain_id' => self::DOMAIN, 'domain' => 'example.test']));
        $this->assertSame([], $loader->load(self::DOMAIN, $state, $context));

        $active = $this->popups->getActivePopups(self::DOMAIN);
        $this->assertSame(['새 팝업', '바뀐 안내'], array_column($active, 'title'), '시작 전 팝업은 빼고, 새 팝업은 같은 순서값에서 앞에');
        $this->assertLessThan(0, (int) $active[0]['popup_id']);
        $this->assertCount(1, $this->repository->findAll(self::DOMAIN), '저장소는 그대로');

        $loader->clear();
        $this->assertSame(['설 연휴 배송 안내'], array_column($this->popups->getActivePopups(self::DOMAIN), 'title'));
    }

    /** @param list<array<string,mixed>> $operations */
    private function previewed(array $operations): string
    {
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan($operations), $this->operator)['change_set_id'];
        $this->site->engine->preview(self::DOMAIN, $id, $this->operator);
        return $id;
    }

    /** 관리자 폼이 넘기는 것처럼 모든 열을 채운 값 @param array<string,mixed> $values @return array<string,mixed> */
    private static function row(array $values): array
    {
        return $values + [
            'title' => '', 'html_content' => '', 'link_url' => null, 'link_target' => '_self', 'position' => 'center', 'width' => 500, 'height' => 0,
            'display_device' => 'all', 'start_date' => null, 'end_date' => null, 'hide_duration' => 24, 'sort_order' => 0, 'is_active' => 1,
        ];
    }
}
