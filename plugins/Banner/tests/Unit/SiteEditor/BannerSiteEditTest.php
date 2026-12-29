<?php
declare(strict_types=1);

namespace Tests\Banner\Unit\SiteEditor;

use Mublo\Contract\SiteEditor\ListItemsContentSchema;
use Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Core\Block\BlockRegistry;
use Mublo\Enum\Block\BlockContentKind;
use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Entity\Domain\Domain;
use Mublo\Infrastructure\Database\Database;
use Mublo\Plugin\Banner\Repository\BannerRepository;
use Mublo\Plugin\Banner\Service\BannerService;
use Mublo\Plugin\Banner\SiteEditor\BannerPreviewOverlay;
use Mublo\Plugin\Banner\SiteEditor\BannerSiteEditHandler;
use Mublo\Plugin\Banner\SiteEditor\BannerSiteEditRestoreHandler;
use Mublo\Plugin\Banner\SiteEditor\BannerSiteEditSnapshot;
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
use Tests\Unit\Service\SiteEditor\Fixture\FakeImagePublisher;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditSqlite;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteMutationRecorder;

/** Banner 플러그인의 banner.add·banner.update 를 실제 BannerService·SQLite 로 확인한다. */
final class BannerSiteEditTest extends TestCase
{
    private const DOMAIN = 7;

    private Database $db;
    private BannerRepository $repository;
    private BannerPreviewOverlay $overlay;
    private BannerService $banners;
    private ContractRegistry $registry;
    private SiteEditHarness $site;
    private SiteEditActor $operator;
    private ?FakeImagePublisher $images = null;
    private int $spring;
    private int $summer;

    protected function setUp(): void
    {
        $this->db = SiteEditSqlite::create();
        $this->db->execute("CREATE TABLE banners (
            banner_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, title TEXT NOT NULL, pc_image_url TEXT NOT NULL,
            mo_image_url TEXT NULL, link_url TEXT NULL, link_target TEXT NOT NULL DEFAULT '_self', sort_order INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1, start_date TEXT NULL, end_date TEXT NULL, extras TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)");

        $this->repository = new BannerRepository($this->db);
        $this->overlay = new BannerPreviewOverlay($this->repository);
        $this->banners = new BannerService($this->repository, null, new SqliteMutationRecorder($this->db), $this->overlay);

        $this->registry = new ContractRegistry();
        $this->registry->register(SiteEditorOperationHandlerInterface::class, 'banner', fn () => new BannerSiteEditHandler($this->banners, $this->repository, $this->images));
        $this->registry->register(SiteEditorResourceRestoreHandlerInterface::class, 'banner', fn () => new BannerSiteEditRestoreHandler($this->banners, $this->repository));
        $this->registry->register(SiteEditorPreviewOverlayInterface::class, 'banner', fn () => $this->overlay);
        $this->site = new SiteEditHarness($this->registry, $this->db, SiteEditHarness::skins(['basic']));
        $this->operator = SiteEditActor::admin(3, false);

        $this->spring = (int) $this->banners->create(self::DOMAIN, ['title' => '봄 세일', 'pc_image_url' => '/storage/spring.jpg', 'mo_image_url' => '/storage/spring-m.jpg', 'link_url' => '/sale'])->get('banner_id');
        $this->summer = (int) $this->banners->create(self::DOMAIN, ['title' => '여름 예고', 'pc_image_url' => '/storage/summer.jpg', 'is_active' => 0, 'sort_order' => 1])->get('banner_id');
        // 패키지가 저장 이벤트로 남긴 확장 값 — banner.update 는 건드리지 않아야 한다.
        $this->repository->updateWithDomain($this->spring, self::DOMAIN, ['extras' => '{"badge":"HOT"}']);
    }

    public function testCatalogAndAdminSavesAreRecorded(): void
    {
        $this->assertSame('banner.update', array_key_last($this->site->engine->toolCatalog()));
        $this->assertArrayHasKey('banner.update', $this->site->engine->availableTools(self::DOMAIN, SiteEditActor::api()));

        $revision = fn (): int => (new SqliteMutationRecorder($this->db))->resourceRevisions(self::DOMAIN, ['banner:' . $this->spring])['banner:' . $this->spring]['revision'];
        $this->assertSame(1, $revision());
        $this->banners->updateOrder(self::DOMAIN, [['banner_id' => $this->spring, 'sort_order' => 0]]);
        $this->assertSame(1, $revision(), '순서가 그대로면 기록하지 않는다');
        $this->banners->updateOrder(self::DOMAIN, [['banner_id' => $this->spring, 'sort_order' => 4]]);
        $this->assertSame(2, $revision());
    }

    public function testUpdateKeepsImagesAndExtrasThenRestores(): void
    {
        $before = $this->repository->findRow($this->spring, self::DOMAIN);
        $id = $this->previewed([
            SiteEditHarness::op('op_01', 'banner.update', ['banner' => $this->spring], [
                'title' => '봄 세일 마감 임박', 'link_url' => 'shop.example.com/spring', 'link_target' => '_blank', 'end_date' => '2027-03-31',
            ]),
            SiteEditHarness::op('op_02', 'banner.update', ['banner' => $this->summer], ['is_active' => true, 'sort_order' => 0]),
        ]);

        $this->site->engine->apply(self::DOMAIN, $id, $this->operator);

        $spring = $this->repository->findRow($this->spring, self::DOMAIN);
        $this->assertSame(
            ['봄 세일 마감 임박', 'https://shop.example.com/spring', '_blank', '2027-03-31', '/storage/spring.jpg', '/storage/spring-m.jpg', '{"badge":"HOT"}'],
            [$spring['title'], $spring['link_url'], $spring['link_target'], $spring['end_date'], $spring['pc_image_url'], $spring['mo_image_url'], $spring['extras']],
            '이미지·extras 는 그대로'
        );
        $this->assertSame(1, (int) $this->repository->findRow($this->summer, self::DOMAIN)['is_active']);

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);

        $this->assertSame($before, $this->repository->findRow($this->spring, self::DOMAIN) + ['updated_at' => $before['updated_at']]);
        $this->assertSame(0, (int) $this->repository->findRow($this->summer, self::DOMAIN)['is_active']);
    }

    public function testRejectsBadInput(): void
    {
        $validate = fn (array $input, mixed $banner = null) => fn () => $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'banner.update', ['banner' => $banner ?? $this->spring], $input),
        ]), $this->operator);

        foreach ([
            [],
            ['pc_image_url' => '/storage/x.jpg'],
            ['extras' => []],
            ['title' => ''],
            ['title' => '<b>굵게</b>'],
            ['link_url' => 'javascript:alert(1)'],
            ['link_url' => '/a b'],
            ['link_target' => 'new'],
            ['sort_order' => -1],
            ['is_active' => 'yes'],
            ['end_date' => '2027-13-01'],
            ['start_date' => '2027-04-01', 'end_date' => '2027-03-01'],
        ] as $input) {
            SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate($input));
        }
        SiteEditHarness::assertRejected(SiteEditErrorCode::TARGET_NOT_FOUND, $validate(['title' => 'x'], 999));
        SiteEditHarness::assertRejected(SiteEditErrorCode::TOOL_NOT_SUPPORTED, fn () => $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'banner.add', [], ['title' => '새 배너', 'asset_id' => 1]),
        ]), $this->operator), '이미지 게시기가 없으면 banner.add 는 없다');
    }

    public function testAddedBannerShowsInABannerBlockOfTheSameChangeSetAndRestoreDeletesIt(): void
    {
        $images = new FakeImagePublisher();
        $this->withPublisher($images);
        BlockRegistry::registerContentType('banner', BlockContentKind::PLUGIN->value, '배너', 'Mublo\\Core\\Block\\Renderer\\MenuRenderer', null, [
            'capabilities' => BlockRegistry::capabilities(skin: true, items: true, count: true, style: true, aos: true, customConfig: true),
        ]);
        $this->registry->register(SiteEditorContentSchemaInterface::class, 'banner', fn () => new ListItemsContentSchema(
            ['banner'],
            fn (int $domainId): array => array_map(static fn (array $b): array => ['id' => $b['id'], 'label' => (string) $b['label']], $this->banners->getListForBlock($domainId)),
            1
        ));
        try {
            $id = $this->previewed([
                SiteEditHarness::op('op_01', 'banner.add', [], [
                    'title' => '가을 세일', 'asset_id' => 12, 'mobile_asset_id' => 13, 'link_url' => '/autumn', 'link_target' => '_blank', 'end_date' => '2099-10-31',
                ]),
                SiteEditHarness::op('op_02', 'block.add', ['slot' => ['position' => 'index']], [
                    'row' => ['admin_title' => '가을 배너'],
                    'columns' => [['content_type' => 'banner', 'skin' => 'basic', 'items' => [['$ref' => 'op_01.result.banner_id'], (string) $this->spring]]],
                ]),
            ]);
            $preview = $this->site->engine->preview(self::DOMAIN, $id, $this->operator);
            $this->assertNull($this->repository->findRow((int) $preview['results']['op_01']['banner_id'], self::DOMAIN), '미리보기는 저장하지 않는다');
            $state = $this->site->engine->previewState(self::DOMAIN, $preview['preview_token'])['state'];
            $draftId = (int) $preview['results']['op_01']['banner_id'];
            // 블록 미리보기는 실제 스킨 파일을 찾아 이 테스트에서는 배너 overlay 만 싣는다.
            $this->assertTrue($this->overlay->load(self::DOMAIN, $state['resources'])->isSuccess());
            $rows = $this->banners->findByIds(self::DOMAIN, [$draftId, $this->spring]);
            $this->assertSame(['가을 세일', '봄 세일'], array_column($rows, 'title'), '새 배너가 미리보기 배너 블록에 나온다');
            $this->assertSame('/storage/D7/site/ai/a12-content.png', $rows[0]['pc_image_url']);
            $this->overlay->clear();

            $applied = $this->site->engine->apply(self::DOMAIN, $id, $this->operator);
            $bannerId = (int) $applied['results']['op_01']['banner_id'];
            $banner = $this->repository->findRow($bannerId, self::DOMAIN);
            $this->assertSame(
                ['가을 세일', '/storage/D7/site/ai/a12-content.png', '/storage/D7/site/ai/a13-content.png', '/autumn', '_blank', '2099-10-31', 1],
                [$banner['title'], $banner['pc_image_url'], $banner['mo_image_url'], $banner['link_url'], $banner['link_target'], $banner['end_date'], (int) $banner['is_active']]
            );
            $row = $this->site->blocks->getRow(self::DOMAIN, (int) $applied['results']['op_02']['row_id']);
            $items = $row?->columns[0]['content_items'] ?? null;
            $items = is_string($items) ? json_decode($items, true) : $items;
            $this->assertSame([(string) $bannerId, (string) $this->spring], array_map(static fn (mixed $i): string => (string) (is_array($i) ? $i['id'] : $i), (array) $items), '블록이 새 배너 ID 를 가리킨다');

            $this->site->engine->restore(self::DOMAIN, $id, $this->operator);
            $this->assertNull($this->repository->findRow($bannerId, self::DOMAIN), '되돌리면 만든 배너를 지운다');
        } finally {
            BlockRegistry::unregisterContentType('banner');
        }
    }

    public function testAddRejectsMissingImagesAndBadInput(): void
    {
        $this->withPublisher(new FakeImagePublisher());
        $validate = fn (array $input) => fn () => $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'banner.add', [], $input),
        ]), $this->operator);

        foreach ([
            ['title' => '이미지 없음'],
            ['asset_id' => 12],
            ['title' => '문자 id', 'asset_id' => '12'],
            ['title' => '주소', 'asset_id' => 12, 'pc_image_url' => '/storage/x.jpg'],
            ['title' => '링크', 'asset_id' => 12, 'link_url' => 'javascript:alert(1)'],
        ] as $input) {
            SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate($input));
        }
        SiteEditHarness::assertRejected(SiteEditErrorCode::TARGET_NOT_FOUND, $validate(['title' => '없는 자료', 'asset_id' => 404]));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'banner.add', ['banner' => 1], ['title' => 'x', 'asset_id' => 12]),
        ]), $this->operator));
    }

    public function testRestoreRefusesWhenBannerWasDeleted(): void
    {
        $id = $this->site->applied(self::DOMAIN, [
            SiteEditHarness::op('op_01', 'banner.update', ['banner' => $this->spring], ['title' => '새 제목']),
        ], $this->operator);
        $this->banners->delete(self::DOMAIN, $this->spring);

        SiteEditHarness::assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->site->engine->restore(self::DOMAIN, $id, $this->operator));
    }

    public function testSnapshotSummarisesBanners(): void
    {
        $banners = (new BannerSiteEditSnapshot($this->repository))->snapshot(self::DOMAIN)['banners'];

        $this->assertSame([
            'banner_id' => $this->spring, 'title' => '봄 세일', 'is_active' => true, 'start_date' => null, 'end_date' => null,
            'link_url' => '/sale', 'link_target' => '_self', 'sort_order' => 0, 'has_mobile_image' => true,
        ], $banners[0]);
        $this->assertFalse($banners[1]['is_active']);
    }

    public function testPreviewOverlayFeedsTheBannerBlock(): void
    {
        $id = $this->previewed([
            SiteEditHarness::op('op_01', 'banner.update', ['banner' => $this->spring], ['title' => '미리 본 제목']),
            SiteEditHarness::op('op_02', 'banner.update', ['banner' => $this->summer], ['is_active' => true]),
        ]);
        $token = $this->site->engine->preview(self::DOMAIN, $id, $this->operator)['preview_token'];
        $state = $this->site->engine->previewState(self::DOMAIN, $token)['state'];

        $loader = $this->loader();
        $this->assertSame([], $loader->load(self::DOMAIN, $state, $this->context()));

        $rows = $this->banners->findByIds(self::DOMAIN, [$this->summer, $this->spring, 999]);
        $this->assertSame(['여름 예고', '미리 본 제목'], array_column($rows, 'title'), '켠 배너가 나오고, 고른 순서대로');
        $this->assertSame(['badge' => 'HOT'], $rows[1]['extras']);
        $this->assertSame('봄 세일', $this->repository->findRow($this->spring, self::DOMAIN)['title'], '저장소는 그대로');

        $loader->clear();
        $this->assertNull($this->overlay->findByIds(self::DOMAIN, [$this->spring]));
    }

    private function withPublisher(FakeImagePublisher $images): void
    {
        // handler 는 처음 쓸 때 만들어진다(ContractRegistry 지연 생성).
        $this->images = $images;
    }

    private function loader(): SitePreviewOverlayLoader
    {
        return new SitePreviewOverlayLoader(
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
    }

    private function context(): Context
    {
        $context = new Context(new Request('GET', '/'));
        $context->setDomainInfo(Domain::fromArray(['domain_id' => self::DOMAIN, 'domain' => 'example.test']));
        return $context;
    }

    /** @param list<array<string,mixed>> $operations */
    private function previewed(array $operations): string
    {
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan($operations), $this->operator)['change_set_id'];
        $this->site->engine->preview(self::DOMAIN, $id, $this->operator);
        return $id;
    }
}
