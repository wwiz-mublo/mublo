<?php
declare(strict_types=1);

namespace Tests\Integration;

use Mublo\Contract\Block\BlockMutationInterface;
use Mublo\Contract\Block\BlockPageMutationInterface;
use Mublo\Infrastructure\Code\CodeGenerator;
use Mublo\Infrastructure\Database\SqlStatementSplitter;
use Mublo\Repository\Menu\MenuItemRepository;
use Mublo\Repository\Menu\MenuTreeRepository;
use Mublo\Repository\SiteEditor\ChangeSetRepository;
use Mublo\Service\Block\BlockKitApplier;
use Mublo\Service\Domain\DomainSettingsService;
use Mublo\Service\Menu\MenuManagementGateway;
use Mublo\Service\Menu\MenuService;
use Mublo\Service\Menu\MenuTreeManagementGateway;
use Mublo\Service\Site\SiteMutationRecorder;
use Mublo\Service\Site\SiteProvisioningGateway;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\Block\BlockOperationHandler;
use Mublo\Service\SiteEditor\Block\BlockResourceRestoreHandler;
use Mublo\Service\SiteEditor\Menu\MenuListOperationHandler;
use Mublo\Service\SiteEditor\Menu\MenuOperationHandler;
use Mublo\Service\SiteEditor\Menu\MenuResourceRestoreHandler;
use Mublo\Service\SiteEditor\Page\PageOperationHandler;
use Mublo\Service\SiteEditor\Page\PageResourceRestoreHandler;
use Mublo\Service\SiteEditor\Site\SiteConfigOperationHandler;
use Mublo\Service\SiteEditor\Site\SiteConfigResourceRestoreHandler;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditEngine;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditHandlerRegistry;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** 메뉴 도구를 실제 메뉴 저장소·메뉴 서비스·MySQL/MariaDB 로 확인한다 — SQLite 대역이 가리는 조회 컬럼까지 본다. */
final class MenuListSiteEditDbTest extends DatabaseTestCase
{
    private const MIGRATIONS = ['004_create_menu_tables', '017_add_menu_layout_override', '031_create_site_mutation_revisions', '033_create_site_change_sets'];
    private const TABLES = [
        'site_edit_previews', 'site_change_set_resources', 'site_change_sets',
        'site_resource_revisions', 'site_revisions', 'site_revision_counters', 'menu_tree', 'menu_items',
    ];

    private MenuService $menus;
    private SiteEditEngine $engine;
    private SiteEditActor $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
        $this->createTable('domain_configs', 'domain_id BIGINT UNSIGNED PRIMARY KEY');
        $this->seed('domain_configs', [['domain_id' => 1]]);
        foreach (self::MIGRATIONS as $file) {
            foreach ((new SqlStatementSplitter())->split((string) file_get_contents(__DIR__ . "/../../database/migrations/{$file}.sql")) as $statement) {
                self::$pdo->exec($statement);
            }
        }
        $this->seed('menu_items', [
            ['item_id' => 1, 'domain_id' => 1, 'menu_code' => 'home', 'label' => '홈', 'url' => '/', 'show_in_footer' => 1, 'footer_order' => 1, 'is_system' => 0],
            ['item_id' => 2, 'domain_id' => 1, 'menu_code' => 'terms', 'label' => '이용약관', 'url' => '/terms', 'show_in_footer' => 1, 'footer_order' => 2, 'is_system' => 1],
            ['item_id' => 3, 'domain_id' => 1, 'menu_code' => 'notice', 'label' => '공지사항', 'url' => '/notice', 'show_in_footer' => 0, 'footer_order' => 0, 'is_system' => 0],
        ]);
        $this->seed('menu_tree', [
            ['node_id' => 11, 'domain_id' => 1, 'menu_code' => 'home', 'path_code' => 'home', 'path_name' => '홈', 'sort_order' => 1],
            ['node_id' => 12, 'domain_id' => 1, 'menu_code' => 'terms', 'path_code' => 'terms', 'path_name' => '이용약관', 'sort_order' => 2],
        ]);

        $recorder = new SiteMutationRecorder($this->db);
        $items = new MenuItemRepository($this->db);
        $trees = new MenuTreeRepository($this->db);
        $codes = $this->createStub(CodeGenerator::class);
        $codes->method('generate')->willReturn('newcode1');
        $this->menus = new MenuService($items, $trees, $codes, mutationRecorder: $recorder);
        $management = new MenuManagementGateway($this->menus, $items);
        $tree = new MenuTreeManagementGateway($this->menus, $trees);
        $settings = $this->createStub(DomainSettingsService::class);
        $provisioning = new SiteProvisioningGateway($this->menus, $settings, $this->createStub(BlockKitApplier::class));
        $menuHandler = new MenuOperationHandler($provisioning, $management, $tree);
        $blocks = $this->createStub(BlockMutationInterface::class);
        $pages = $this->createStub(BlockPageMutationInterface::class);
        $this->engine = new SiteEditEngine($this->db, new ChangeSetRepository($this->db), new SiteEditHandlerRegistry(
            new BlockOperationHandler($blocks, new BlockColumnBuilder(SiteEditHarness::skins([]))),
            new BlockResourceRestoreHandler($blocks, $this->createStub(\Mublo\Contract\Block\BlockRestoreInterface::class)),
            $menuHandler,
            new MenuResourceRestoreHandler($provisioning, $management, $tree),
            new SiteConfigOperationHandler($settings),
            new SiteConfigResourceRestoreHandler($settings),
            new PageOperationHandler($pages, $menuHandler),
            new PageResourceRestoreHandler($pages),
            menuListHandler: new MenuListOperationHandler($management, $management, $provisioning, $menuHandler)
        ), $recorder);
        $this->operator = SiteEditActor::admin(3, false);
    }

    protected function tearDown(): void
    {
        if (self::$pdo !== null) {
            $this->dropTables();
        }
        parent::tearDown();
    }

    public function testFooterChangeAppliesAndRestoresWithTheRealMenuService(): void
    {
        $id = $this->engine->validate(1, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'menu.update', ['menu' => 11], ['label' => '처음으로']),
            SiteEditHarness::op('op_02', 'menu_list.update', ['list' => 'footer'], ['items' => [3, 2, ['label' => '블로그', 'url' => 'https://blog.example']]]),
        ]), $this->operator)['change_set_id'];
        $this->engine->preview(1, $id, $this->operator);
        $this->assertSame(['홈', '이용약관'], $this->footer(), '미리보기는 저장하지 않는다');

        $this->engine->apply(1, $id, $this->operator);
        $this->assertSame(['공지사항', '이용약관', '블로그'], $this->footer());
        $this->assertSame(['home', 'terms'], array_column($this->menus->getTree(1), 'menu_code'));

        $this->engine->restore(1, $id, $this->operator);
        $this->assertSame(['홈', '이용약관'], $this->footer());
        $this->assertSame([], $this->fetchAll("SELECT item_id FROM menu_items WHERE label = '블로그'"));
    }

    public function testAdminFooterSaveBlocksRestore(): void
    {
        $id = $this->engine->validate(1, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'menu_list.update', ['list' => 'footer'], ['items' => [2]]),
        ]), $this->operator)['change_set_id'];
        $this->engine->preview(1, $id, $this->operator);
        $this->engine->apply(1, $id, $this->operator);
        $this->assertTrue($this->menus->saveFooterOrder(1, [1, 2])->isSuccess());

        SiteEditHarness::assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->engine->restore(1, $id, $this->operator));
    }

    public function testSystemMenuCannotBeRemovedFromTheTree(): void
    {
        SiteEditHarness::assertRejected(SiteEditErrorCode::PERMISSION_DENIED, fn () => $this->engine->validate(1, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'menu.remove', ['menu' => 12]),
        ]), $this->operator));
    }

    /** @return list<string> */
    private function footer(): array
    {
        return array_column($this->menus->getFooterMenus(1), 'label');
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            self::$pdo->exec("DROP TABLE IF EXISTS `{$table}`");
        }
    }
}
