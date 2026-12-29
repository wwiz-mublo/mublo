<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Menu;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Infrastructure\Database\Database;
use Mublo\Repository\SiteEditor\ChangeSetRepository;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\Block\BlockOperationHandler;
use Mublo\Service\SiteEditor\Block\BlockResourceRestoreHandler;
use Mublo\Service\SiteEditor\Menu\MenuOperationHandler;
use Mublo\Service\SiteEditor\Menu\MenuResourceRestoreHandler;
use Mublo\Service\SiteEditor\Site\SiteConfigOperationHandler;
use Mublo\Service\SiteEditor\Site\SiteConfigResourceRestoreHandler;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditEngine;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditHandlerRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditSqlite;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteBlockStore;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteMenuStore;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteMutationRecorder;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteSiteSettings;

/** menu.* 도구를 엔진과 실제 트랜잭션(SQLite)으로 확인한다. */
final class MenuSiteEditTest extends TestCase
{
    private const DOMAIN = 7;

    private Database $db;
    private SqliteMenuStore $menus;
    private SqliteMutationRecorder $recorder;
    private SiteEditEngine $engine;
    private SiteEditActor $operator;
    /** @var array<string, array{item_id:int,menu_code:string,node_id:int,path_code:string}> */
    private array $m = [];

    protected function setUp(): void
    {
        $this->db = SiteEditSqlite::create();
        $this->menus = new SqliteMenuStore($this->db);
        $this->recorder = new SqliteMutationRecorder($this->db);
        $blocks = new SqliteBlockStore($this->db);
        $this->engine = new SiteEditEngine($this->db, new ChangeSetRepository($this->db), new SiteEditHandlerRegistry(
            new BlockOperationHandler($blocks, new BlockColumnBuilder(\Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness::skins([]))),
            new BlockResourceRestoreHandler($blocks, $blocks),
            new MenuOperationHandler($this->menus, $this->menus, $this->menus),
            new MenuResourceRestoreHandler($this->menus, $this->menus, $this->menus),
            new SiteConfigOperationHandler($settings = new SqliteSiteSettings($this->db)),
            new SiteConfigResourceRestoreHandler($settings),
            new \Mublo\Service\SiteEditor\Page\PageOperationHandler($pages = new \Tests\Unit\Service\SiteEditor\Fixture\SqlitePageStore($this->db, $blocks), new MenuOperationHandler($this->menus, $this->menus, $this->menus)),
            new \Mublo\Service\SiteEditor\Page\PageResourceRestoreHandler($pages)
        ), $this->recorder);
        $this->operator = SiteEditActor::admin(3, false);

        $this->m['home'] = $this->menus->seed(self::DOMAIN, 'Home');
        $this->m['shop'] = $this->menus->seed(self::DOMAIN, 'Shop');
        $this->m['women'] = $this->menus->seed(self::DOMAIN, 'Women', $this->m['shop']['path_code']);
        $this->m['men'] = $this->menus->seed(self::DOMAIN, 'Men', $this->m['shop']['path_code']);
        $this->m['coats'] = $this->menus->seed(self::DOMAIN, 'Coats', $this->m['men']['path_code']);
        $this->m['board'] = $this->menus->seed(self::DOMAIN, 'Board', null, ['provider_type' => 'package', 'url' => '/board']);
        $this->m['login'] = $this->menus->seed(self::DOMAIN, 'Login', null, ['is_system' => 1]);
    }

    public function testApplyAndRestoreAMixedMenuChangeSet(): void
    {
        $before = $this->menus->outline(self::DOMAIN);
        $this->assertSame(['Home', 'Shop', '  Women', '  Men', '    Coats', 'Board', 'Login'], $before);

        $id = $this->applied([
            $this->op('op_01', 'menu.add', ['parent' => $this->m['shop']['node_id']], ['label' => 'Kids', 'url' => '/kids', 'place' => ['before' => $this->m['women']['node_id']]]),
            $this->op('op_02', 'menu.update', ['menu' => $this->m['home']['node_id']], ['label' => 'Main', 'is_active' => false]),
            $this->op('op_03', 'menu.move', ['menu' => $this->m['men']['node_id']], ['parent' => null, 'place' => ['after' => $this->m['home']['node_id']]]),
            $this->op('op_04', 'menu.remove', ['menu' => $this->m['women']['node_id']]),
            $this->op('op_05', 'menu.move', ['menu' => $this->m['board']['node_id']], ['place' => ['index' => 0]]),
            $this->op('op_06', 'menu.add', ['parent' => ['$ref' => 'op_01.result.placement_id']], ['label' => 'Toys']),
        ]);

        $this->assertSame(['Board', 'Main (off)', 'Men', '  Coats', 'Shop', '  Kids', '    Toys', 'Login'], $this->menus->outline(self::DOMAIN));

        $this->engine->restore(self::DOMAIN, $id, $this->operator);

        $this->assertSame($before, $this->menus->outline(self::DOMAIN));
    }

    public function testPreviewKeepsTreeAndRecordsFinalTreeForRendering(): void
    {
        $id = $this->engine->validate(self::DOMAIN, $this->plan([
            $this->op('op_01', 'menu.add', ['parent' => null], ['label' => 'New']),
        ]), $this->operator)['change_set_id'];

        $preview = $this->engine->preview(self::DOMAIN, $id, $this->operator);

        $this->assertNotContains('New', $this->menus->outline(self::DOMAIN));
        $state = $this->engine->previewState(self::DOMAIN, $preview['preview_token'])['state']['resources'];
        $labels = array_column($state['menu_tree']['after']['placements'], 'label');
        $this->assertContains('New', $labels);
        $this->assertTrue($state['menu:' . 'm008']['created']);
    }

    public function testSystemAndExtensionMenusOnlyAllowLabelAndVisibility(): void
    {
        $this->assertRejected(SiteEditErrorCode::PERMISSION_DENIED, fn () => $this->engine->validate(self::DOMAIN, $this->plan([
            $this->op('op_01', 'menu.update', ['menu' => $this->m['board']['node_id']], ['url' => '/elsewhere']),
        ]), $this->operator));
        $this->assertRejected(SiteEditErrorCode::PERMISSION_DENIED, fn () => $this->engine->validate(self::DOMAIN, $this->plan([
            $this->op('op_01', 'menu.remove', ['menu' => $this->m['login']['node_id']]),
        ]), $this->operator));
        $this->assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->engine->validate(self::DOMAIN, $this->plan([
            $this->op('op_01', 'menu.add', ['parent' => null], ['label' => 'x', 'url' => 'javascript:alert(1)']),
        ]), $this->operator));

        $this->applied([$this->op('op_01', 'menu.update', ['menu' => $this->m['board']['node_id']], ['label' => '커뮤니티'])]);
        $this->assertContains('커뮤니티', $this->menus->outline(self::DOMAIN));
    }

    public function testRestoreIsRejectedWhenSomeoneReorderedTheSameParent(): void
    {
        $id = $this->applied([
            $this->op('op_01', 'menu.add', ['parent' => null], ['label' => 'New']),
        ]);
        $this->db->transaction(function (): void {
            $context = SiteMutationContext::create(self::DOMAIN, SiteMutationContext::SOURCE_ADMIN);
            $this->menus->movePlacement(self::DOMAIN, $this->m['login']['node_id'], null, null, $context);
            $this->recorder->record($context);
        });

        try {
            $this->engine->restore(self::DOMAIN, $id, $this->operator);
            $this->fail('되돌리기가 거절되어야 합니다.');
        } catch (SiteEditorOperationRejectedException $e) {
            $this->assertSame(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, $e->errorCode);
        }
        $this->assertContains('New', $this->menus->outline(self::DOMAIN));
    }

    /** @param list<array<string,mixed>> $operations */
    private function applied(array $operations): string
    {
        $id = $this->engine->validate(self::DOMAIN, $this->plan($operations), $this->operator)['change_set_id'];
        $this->engine->preview(self::DOMAIN, $id, $this->operator);
        $this->engine->apply(self::DOMAIN, $id, $this->operator);
        return $id;
    }

    /** @param list<array<string,mixed>> $operations @return array<string,mixed> */
    private function plan(array $operations): array
    {
        return ['schema_version' => 1, 'operations' => $operations];
    }

    /** @param array<string,mixed> $target @param array<string,mixed> $input @return array<string,mixed> */
    private function op(string $id, string $tool, array $target, array $input = []): array
    {
        return ['op_id' => $id, 'tool' => $tool, 'target' => $target, 'input' => $input];
    }

    private function assertRejected(string $code, callable $work): void
    {
        try {
            $work();
            $this->fail("{$code} 로 거절되어야 합니다.");
        } catch (SiteEditorOperationRejectedException $e) {
            $this->assertSame($code, $e->errorCode, $e->getMessage());
        }
    }
}
