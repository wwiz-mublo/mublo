<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Preview;

use Mublo\Service\Frame\FrameReadOverlay;

use Mublo\Contract\Block\BlockRowSnapshot;
use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Core\Result\Result;
use Mublo\Service\Block\BlockRenderService;
use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Entity\Domain\Domain;
use Mublo\Service\Block\BlockColumnPayloadNormalizer;
use Mublo\Service\Block\BlockContentSanitizer;
use Mublo\Service\Block\BlockPageReadOverlay;
use Mublo\Service\Block\BlockReadOverlay;
use Mublo\Service\Block\BlockSkinService;
use Mublo\Service\Board\BoardGroupReadOverlay;
use Mublo\Service\Board\BoardReadOverlay;
use Mublo\Service\Menu\MenuReadOverlay;
use Mublo\Service\Site\ThemeReadOverlay;
use Mublo\Service\SiteEditor\Preview\SitePreviewOverlayLoader;
use Mublo\Service\SiteEditor\SiteEditActor;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** 미리보기 상태가 렌더러가 읽는 overlay 로 바르게 옮겨지는지 확인한다. */
final class SitePreviewOverlayLoaderTest extends TestCase
{
    private const DOMAIN = 7;

    private SiteEditHarness $site;
    private SiteEditActor $operator;
    private BlockReadOverlay $blockOverlay;
    private MenuReadOverlay $menuOverlay;
    private ThemeReadOverlay $themeOverlay;
    private BoardReadOverlay $boardOverlay;
    private SitePreviewOverlayLoader $loader;
    private BlockPageReadOverlay $pageOverlay;
    /** @var list<Context> */
    private array $reapplied = [];

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
        $this->operator = SiteEditActor::admin(3, false);
        $this->blockOverlay = new BlockReadOverlay(new BlockColumnPayloadNormalizer(new BlockContentSanitizer(), new BlockSkinService()));
        $this->menuOverlay = new MenuReadOverlay();
        $this->themeOverlay = new ThemeReadOverlay();
        $this->boardOverlay = new BoardReadOverlay();
        $this->loader = new SitePreviewOverlayLoader(
            $this->blockOverlay,
            $this->menuOverlay,
            $this->themeOverlay,
            $this->boardOverlay,
            new BoardGroupReadOverlay(),
            $this->site->blocks,
            $this->site->menus,
            new ContractRegistry(),
            function (Context $context): void {
                $this->reapplied[] = $context;
            },
            $this->pageOverlay = new BlockPageReadOverlay(),
            $this->site->pages
        );
    }

    public function testMainScreenBlocksMergeChangedGlobalRowsWithLiveMainOnlyRows(): void
    {
        $a = $this->site->blocks->seed(self::DOMAIN, ['position' => 'contenthead'], 'A');
        $this->site->blocks->seed(self::DOMAIN, ['position' => 'contenthead', 'menu' => SitePreviewOverlayLoader::MAIN_ONLY_MENU], 'Main only');
        $this->site->blocks->seed(self::DOMAIN, ['position' => 'contenthead', 'menu' => 'shop'], 'Shop only');

        $state = $this->previewState([
            SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'contenthead']], ['row' => ['admin_title' => 'New'], 'columns' => [SiteEditHarness::htmlColumn('<p>n</p>')], 'place' => ['before' => $a]]),
            SiteEditHarness::op('op_02', 'block.update', ['row' => $a], ['row' => ['admin_title' => 'A2']]),
        ]);

        $this->assertSame([], $this->loader->load(self::DOMAIN, $state, $this->context('/')));

        $rows = $this->blockOverlay->positionRows(self::DOMAIN, 'contenthead', null, true);
        $this->assertNotNull($rows);
        $titles = array_map(static fn (BlockRowSnapshot $r): string => (string) $r->row['admin_title'], $rows);
        $this->assertContains('Main only', $titles, '메인 전용 행은 운영 값으로 함께 그린다');
        $this->assertNotContains('Shop only', $titles, '다른 메뉴의 행은 섞지 않는다');
        $this->assertSame(['New', 'A2'], array_values(array_diff($titles, ['Main only'])));
        $this->assertLessThan(0, $rows[array_search('New', $titles, true)]->rowId, '만든 행은 음수 임시 ID');
        $this->assertSame($a, $rows[array_search('A2', $titles, true)]->rowId);
        $this->assertNull($this->blockOverlay->positionRows(self::DOMAIN, 'contenthead', null, false), '이번 요청이 그리지 않는 범위는 등록하지 않는다');
    }

    public function testNewBlockIsPreviewedNextToALiveBlockWithRawJs(): void
    {
        $a = $this->site->blocks->seed(self::DOMAIN, ['position' => 'index'], 'A');
        $state = $this->previewState([
            SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'index']], ['row' => ['admin_title' => 'New'], 'columns' => [SiteEditHarness::htmlColumn('<p>n</p>')], 'place' => ['after' => $a]]),
        ]);
        // 운영자가 관리자에서 스크립트를 넣어 둔 블록. 사이트 편집 도구로는 만들 수 없어 상태에 직접 넣는다.
        $found = 0;
        foreach ($state['resources'] as $id => $resource) {
            foreach (is_array($resource['after']['rows'] ?? null) ? $resource['after']['rows'] : [] as $i => $row) {
                if ((int) ($row['row_id'] ?? 0) === $a) {
                    $state['resources'][$id]['after']['rows'][$i]['columns'] = [['column_id' => 5, 'content_type' => 'html', 'content_config' => ['html' => '<p>a</p>', 'js' => 'run();'], 'is_active' => 1]];
                    $found++;
                }
            }
        }
        $this->assertSame(1, $found);

        $this->assertSame([], $this->loader->load(self::DOMAIN, $state, $this->context('/')));
        $rows = $this->blockOverlay->positionRows(self::DOMAIN, 'index', null, true);
        $this->assertSame(['A', 'New'], array_map(static fn (BlockRowSnapshot $r): string => (string) $r->row['admin_title'], $rows ?? []));
    }

    public function testMainContentIsRegisteredWithoutAMenuEvenWhenHomeIsAMenu(): void
    {
        // 홈 메뉴(url '/')가 있으면 메인 화면의 현재 메뉴 코드가 채워진다. 그래도 index 는
        // 스킨이 메뉴 코드 없이 그리므로(BlockHelper::index) 메뉴 없는 키로 등록해야 한다.
        $a = $this->site->blocks->seed(self::DOMAIN, ['position' => 'index'], 'A');
        $state = $this->previewState([
            SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'index']], ['row' => ['admin_title' => 'New'], 'columns' => [SiteEditHarness::htmlColumn('<p>n</p>')], 'place' => ['before' => $a]]),
        ]);

        $this->assertSame([], $this->loader->load(self::DOMAIN, $state, $this->context('/', 'home')));

        $rows = $this->blockOverlay->positionRows(self::DOMAIN, 'index', null, true);
        $this->assertSame(['New', 'A'], array_map(static fn (BlockRowSnapshot $r): string => (string) $r->row['admin_title'], $rows ?? []));
        $this->assertNull($this->blockOverlay->positionRows(self::DOMAIN, 'index', 'home', true));
    }

    public function testMenuPageThatOnlyChangedItsMenuSlotKeepsLiveGlobalRows(): void
    {
        $this->site->blocks->seed(self::DOMAIN, ['position' => 'left'], 'Global');
        $this->site->blocks->seed(self::DOMAIN, ['position' => 'left', 'menu' => 'shop'], 'Shop');
        $state = $this->previewState([
            SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'left', 'menu' => 'shop']], ['row' => ['admin_title' => 'Shop new'], 'columns' => [SiteEditHarness::htmlColumn('<p>s</p>')]]),
        ]);

        $this->assertSame([], $this->loader->load(self::DOMAIN, $state, $this->context('/shop', 'shop')));
        $titles = array_map(static fn (BlockRowSnapshot $r): string => (string) $r->row['admin_title'], $this->blockOverlay->positionRows(self::DOMAIN, 'left', 'shop', false) ?? []);
        $this->assertEqualsCanonicalizing(['Global', 'Shop', 'Shop new'], $titles);

        $this->loader->clear();
        $this->assertSame([], $this->loader->load(self::DOMAIN, $state, $this->context('/about', 'about')));
        $this->assertNull($this->blockOverlay->positionRows(self::DOMAIN, 'left', 'about', false), '바뀌지 않은 범위는 운영 화면 그대로');
    }

    public function testMenuTreeAndSiteSettingsAreOverlaid(): void
    {
        $home = $this->site->menus->seed(self::DOMAIN, 'Home');
        $state = $this->previewState([
            SiteEditHarness::op('op_01', 'menu.add', ['parent' => $home['node_id']], ['label' => 'Child', 'url' => '/child']),
            SiteEditHarness::op('op_02', 'site.update', [], ['site_title' => '미리보기 이름']),
            SiteEditHarness::op('op_03', 'theme.apply', [], ['frame' => 'basic']),
            SiteEditHarness::op('op_04', 'company.update', [], ['name' => '미리보기 상호']),
            SiteEditHarness::op('op_05', 'seo.update', [], ['meta_title' => '미리보기 검색 제목']),
        ]);
        $context = $this->context('/');

        $this->assertSame([], $this->loader->load(self::DOMAIN, $state, $context));

        $tree = $this->menuOverlay->tree(self::DOMAIN) ?? [];
        $this->assertSame(['Home', 'Home > Child'], array_map(static fn ($e): string => $e->pathName, $tree));
        $this->assertSame($home['node_id'], $tree[0]->nodeId);
        $this->assertLessThan(0, $tree[1]->nodeId, '새 배치는 음수 임시 ID');
        $snapshot = $this->themeOverlay->snapshot(self::DOMAIN);
        $this->assertSame('미리보기 이름', $snapshot?->siteConfig['site_title']);
        $this->assertSame('basic', $snapshot?->themeConfig['frame']);
        $this->assertSame('미리보기 상호', $snapshot?->companyConfig['name']);
        $this->assertSame('미리보기 검색 제목', $snapshot?->seoConfig['meta_title']);
        $this->assertSame([$context], $this->reapplied, '설정을 덧씌운 뒤 Context 를 다시 계산한다');
    }

    public function testFramesAreOverlaidAsPublishedOrSkin(): void
    {
        $this->site->frames->saveDraft(self::DOMAIN, 'footer', '<footer>운영</footer>');
        $this->site->frames->publish(self::DOMAIN, 'footer');
        $state = $this->previewState([
            SiteEditHarness::op('op_01', 'frame.update', ['part' => 'header'], ['html_draft' => ['request' => 'x', 'html' => '<header>미리보기</header>', 'css' => '.h{}']]),
            SiteEditHarness::op('op_02', 'frame.revert', ['part' => 'footer']),
        ]);
        $frames = new FrameReadOverlay();
        $loader = $this->loaderWithFrames($frames);

        $this->assertSame([], $loader->load(self::DOMAIN, $state, $this->context('/')));
        $this->assertSame(['html' => '<header>미리보기</header>', 'css' => '.h{}', 'js' => ''], $frames->get(self::DOMAIN, 'header'));
        $this->assertTrue($frames->has(self::DOMAIN, 'footer'));
        $this->assertNull($frames->get(self::DOMAIN, 'footer'), '되돌린 파트는 파일 스킨');

        $loader->clear();
        $this->assertFalse($frames->has(self::DOMAIN, 'header'));
    }

    public function testFrameChangesFailPreviewWithoutFrameOverlay(): void
    {
        $state = $this->previewState([
            SiteEditHarness::op('op_01', 'frame.revert', ['part' => 'header']),
        ]);
        $this->assertSame(['이 사이트는 헤더·푸터 미리보기를 지원하지 않습니다.'], $this->loader->load(self::DOMAIN, $state, $this->context('/')));
    }

    public function testNewAndChangedPagesAreOverlaidWithTheirRows(): void
    {
        $live = $this->site->pages->seed(self::DOMAIN, 'event', '이벤트');
        $state = $this->previewState([
            SiteEditHarness::op('op_01', 'page.add', [], ['page_code' => 'about', 'page_title' => '회사 소개']),
            SiteEditHarness::op('op_02', 'block.add', ['slot' => ['page_id' => ['$ref' => 'op_01.result.page_id']]], ['row' => ['admin_title' => '소개'], 'columns' => [SiteEditHarness::htmlColumn('<p>a</p>')]]),
            SiteEditHarness::op('op_03', 'page.update', ['page' => $live], ['page_title' => '여름 이벤트']),
        ]);

        $this->assertSame([], $this->loader->load(self::DOMAIN, $state, $this->context('/p/about')));

        $draft = $this->pageOverlay->pageByCode(self::DOMAIN, 'about');
        $this->assertNotNull($draft);
        $this->assertLessThan(0, $draft->getPageId(), '새 페이지는 음수 임시 ID');
        $this->assertSame('회사 소개', $draft->getPageTitle());
        $this->assertSame(['소개'], array_map(static fn ($r): string => $r->row['admin_title'], $this->blockOverlay->pageRows($draft->getPageId()) ?? []));
        $this->assertSame('여름 이벤트', $this->pageOverlay->page($live)?->getPageTitle());
        $this->assertSame('event', $this->pageOverlay->page($live)?->getPageCode());

        $this->loader->clear();
        $this->assertNull($this->pageOverlay->pageByCode(self::DOMAIN, 'about'));
    }

    public function testAnyFailureClearsEverythingAndRestoresTheLiveContext(): void
    {
        $context = $this->context('/');
        $live = $context->getDomainInfo();
        $state = ['resources' => [
            'config:site' => ['resource_type' => 'config', 'created' => false, 'after' => ['values' => ['site_title' => 'x']]],
            'board:3' => ['resource_type' => 'board', 'created' => false, 'after' => ['board_slug' => 'notice', 'board_name' => 'N', 'group_id' => 1]],
        ]];

        $errors = $this->loader->load(self::DOMAIN, $state, $context);

        $this->assertNotSame([], $errors, '게시판 기능이 없으면 게시판 미리보기를 할 수 없다');
        $this->assertNull($this->themeOverlay->snapshot(self::DOMAIN), '먼저 등록한 설정 overlay 도 지운다');
        $this->assertSame($live, $context->getDomainInfo());
    }

    public function testExtensionOverlaysGetOnlyTheirResourcesAndBlockCacheIsBypassed(): void
    {
        $faq = $this->extensionOverlay(['faq_item'], true);
        $other = $this->extensionOverlay(['popup'], true);
        $contracts = new ContractRegistry();
        $contracts->register(SiteEditorPreviewOverlayInterface::class, 'faq', $faq);
        $contracts->register(SiteEditorPreviewOverlayInterface::class, 'popup', $other);
        $renderer = $this->createMock(BlockRenderService::class);
        $renderer->expects($this->once())->method('bypassCacheForRequest');
        $state = ['resources' => [
            'faq_item:4' => ['resource_type' => 'faq_item', 'created' => false, 'after' => ['question' => 'Q']],
            'config:site' => ['resource_type' => 'config', 'created' => false, 'after' => ['values' => ['site_title' => 'x']]],
        ]];

        $this->assertSame([], $this->loaderWith($contracts, $renderer)->load(self::DOMAIN, $state, $this->context('/faq')));

        $this->assertSame([['faq_item:4']], $faq->loaded);
        $this->assertSame([], $other->loaded, '맡은 자원이 없는 확장은 부르지 않는다(운영 데이터를 그대로 읽는다)');
    }

    public function testFailingExtensionOverlayClearsEveryOverlayAndKeepsTheCache(): void
    {
        $faq = $this->extensionOverlay(['faq_item'], true);
        $broken = $this->extensionOverlay(['popup'], false);
        $contracts = new ContractRegistry();
        $contracts->register(SiteEditorPreviewOverlayInterface::class, 'faq', $faq);
        $contracts->register(SiteEditorPreviewOverlayInterface::class, 'popup', $broken);
        $renderer = $this->createMock(BlockRenderService::class);
        $renderer->expects($this->never())->method('bypassCacheForRequest');
        $state = ['resources' => [
            'faq_item:4' => ['resource_type' => 'faq_item', 'created' => false, 'after' => ['question' => 'Q']],
            'popup:1' => ['resource_type' => 'popup', 'created' => true, 'after' => []],
        ]];

        $errors = $this->loaderWith($contracts, $renderer)->load(self::DOMAIN, $state, $this->context('/'));

        $this->assertSame(['팝업 미리보기 실패'], $errors);
        $this->assertSame(1, $faq->cleared, '먼저 채운 확장 overlay 도 지운다');
    }

    /** @param list<string> $types */
    private function extensionOverlay(array $types, bool $ok): SiteEditorPreviewOverlayInterface
    {
        return new class ($types, $ok) implements SiteEditorPreviewOverlayInterface {
            /** @var list<list<string>> */
            public array $loaded = [];
            public int $cleared = 0;

            /** @param list<string> $types */
            public function __construct(private array $types, private bool $ok)
            {
            }

            public function resourceTypes(): array
            {
                return $this->types;
            }

            public function load(int $domainId, array $resources): Result
            {
                $this->loaded[] = array_keys($resources);
                return $this->ok ? Result::success() : Result::failure('팝업 미리보기 실패');
            }

            public function clear(): void
            {
                $this->cleared++;
            }
        };
    }

    private function loaderWithFrames(FrameReadOverlay $frames): SitePreviewOverlayLoader
    {
        return new SitePreviewOverlayLoader(
            $this->blockOverlay,
            $this->menuOverlay,
            $this->themeOverlay,
            $this->boardOverlay,
            new BoardGroupReadOverlay(),
            $this->site->blocks,
            $this->site->menus,
            new ContractRegistry(),
            static function (): void {
            },
            $this->pageOverlay,
            $this->site->pages,
            null,
            $frames
        );
    }

    private function loaderWith(ContractRegistry $contracts, BlockRenderService $renderer): SitePreviewOverlayLoader
    {
        return new SitePreviewOverlayLoader(
            $this->blockOverlay,
            $this->menuOverlay,
            $this->themeOverlay,
            $this->boardOverlay,
            new BoardGroupReadOverlay(),
            $this->site->blocks,
            $this->site->menus,
            $contracts,
            static function (): void {
            },
            $this->pageOverlay,
            $this->site->pages,
            $renderer
        );
    }

    /** @param list<array<string,mixed>> $operations @return array<string,mixed> */
    private function previewState(array $operations): array
    {
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan($operations), $this->operator)['change_set_id'];
        $token = $this->site->engine->preview(self::DOMAIN, $id, $this->operator)['preview_token'];
        return $this->site->engine->previewState(self::DOMAIN, $token)['state'];
    }

    private function context(string $path, ?string $menuCode = null): Context
    {
        $context = new Context(new Request('GET', $path));
        $context->setDomainInfo(Domain::fromArray(['domain_id' => self::DOMAIN, 'domain' => 'example.test', 'site_config' => ['site_title' => '운영 이름']]));
        $context->setCurrentMenuCode($menuCode);
        return $context;
    }
}
