<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor;

use Mublo\Contract\Block\HtmlBlockDraftInterface;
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

/**
 * 엔진 + 블록 도구 + 블록 되돌리기를 실제 트랜잭션(SQLite)으로 묶어 확인한다.
 */
final class SiteEditEngineTest extends TestCase
{
    private const DOMAIN = 7;
    private const INDEX = ['position' => 'index'];

    private Database $db;
    private SqliteBlockStore $blocks;
    private SqliteMutationRecorder $recorder;
    private ChangeSetRepository $changeSets;
    private SiteEditEngine $engine;
    private SiteEditActor $operator;

    protected function setUp(): void
    {
        $this->db = SiteEditSqlite::create();
        $this->blocks = new SqliteBlockStore($this->db);
        $this->recorder = new SqliteMutationRecorder($this->db);
        $this->changeSets = new ChangeSetRepository($this->db);
        $html = new class implements HtmlBlockDraftInterface {
            public function prompts(int $domainId, string $request, ?array $current = null): array
            {
                return ['system' => '', 'user' => '', 'schema' => []];
            }

            public function finalize(int $domainId, string $scopeKey, string $request, array $result, ?array $current = null): array
            {
                return ['html' => '<div class="scoped">' . $result['html'] . '</div>', 'css' => $result['css'], 'notes' => '', 'audit' => [], 'warnings' => []];
            }
        };
        $registry = new SiteEditHandlerRegistry(
            new BlockOperationHandler($this->blocks, new BlockColumnBuilder(\Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness::skins([]), $html)),
            new BlockResourceRestoreHandler($this->blocks, $this->blocks),
            new MenuOperationHandler($menus = new SqliteMenuStore($this->db), $menus, $menus),
            new MenuResourceRestoreHandler($menus, $menus, $menus),
            new SiteConfigOperationHandler($settings = new SqliteSiteSettings($this->db)),
            new SiteConfigResourceRestoreHandler($settings),
            new \Mublo\Service\SiteEditor\Page\PageOperationHandler($pages = new \Tests\Unit\Service\SiteEditor\Fixture\SqlitePageStore($this->db, $this->blocks), new MenuOperationHandler($menus, $menus, $menus)),
            new \Mublo\Service\SiteEditor\Page\PageResourceRestoreHandler($pages)
        );
        $this->engine = new SiteEditEngine($this->db, $this->changeSets, $registry, $this->recorder);
        $this->operator = SiteEditActor::admin(3, false);
    }

    public function testPreviewRollsBackAndApplyCommitsWithOneCorrelatedRevision(): void
    {
        $first = $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $this->blocks->seed(self::DOMAIN, self::INDEX, 'B');

        $validated = $this->engine->validate(self::DOMAIN, $this->plan([
            $this->op('op_01', 'block.add', ['slot' => self::INDEX], [
                'row' => ['admin_title' => '신상품'],
                'columns' => [$this->htmlColumn('<p>new</p>')],
                'place' => ['before' => $first],
            ]),
            $this->op('op_02', 'block.toggle', ['row' => ['$ref' => 'op_01.result.row_id']], ['active' => false]),
        ]), $this->operator);
        $id = $validated['change_set_id'];

        $preview = $this->engine->preview(self::DOMAIN, $id, $this->operator);

        $this->assertSame(['A', 'B'], $this->titles(), '미리보기는 사이트를 바꾸지 않는다');
        $this->assertSame([], $this->recorder->recorded, '미리보기는 사이트 변경을 기록하지 않는다');
        $state = $this->engine->previewState(self::DOMAIN, $preview['preview_token']);
        $this->assertNotNull($state);
        $slot = $state['state']['resources']['block_order:screen:index'];
        $this->assertSame(['신상품', 'A', 'B'], array_map(static fn (array $r): string => $r['row']['admin_title'], $slot['after']['rows']));
        $this->assertSame(0, $slot['after']['rows'][0]['row']['is_active']);
        $this->assertNull($this->engine->previewState(99, $preview['preview_token']), '다른 사이트 토큰은 읽지 못한다');

        $applied = $this->engine->apply(self::DOMAIN, $id, $this->operator);

        $this->assertSame(['신상품', 'A', 'B'], $this->titles());
        $newRow = $this->blocks->getRow(self::DOMAIN, (int) $applied['results']['op_01']['row_id']);
        $this->assertSame(0, $newRow->row['is_active']);
        $this->assertSame('<div class="scoped"><p>new</p></div>', $newRow->columns[0]['content_config']['html']);
        $this->assertCount(1, $this->recorder->recorded, '묶음 전체가 사이트 변경 한 건이다');
        $this->assertSame($id, $this->recorder->recorded[0]->correlationId);
        $this->assertSame(SiteMutationContext::SOURCE_ADMIN, $this->recorder->recorded[0]->source);
        $this->assertSame(ChangeSetRepository::STATUS_APPLIED, $this->changeSets->find(self::DOMAIN, $id)['status']);
        $this->assertNull($this->engine->previewState(self::DOMAIN, $preview['preview_token']), '적용한 뒤에는 미리보기가 끝난다');
    }

    public function testMainContentSlotIgnoresAMenuScope(): void
    {
        // index(메인 화면 본문)는 저장 경로가 position_menu 를 비운다 — 변경안이 menu 를 붙여 와도
        // 같은 정렬 범위로 다뤄야 끼워 넣기가 실제 행과 어긋나지 않는다.
        $first = $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $id = $this->engine->validate(self::DOMAIN, $this->plan([
            $this->op('op_01', 'block.add', ['slot' => ['position' => 'index', 'menu' => '__index__']], [
                'row' => ['admin_title' => '맨 위'],
                'columns' => [$this->htmlColumn('<p>top</p>')],
                'place' => ['index' => 0],
            ]),
        ]), $this->operator)['change_set_id'];

        $preview = $this->engine->preview(self::DOMAIN, $id, $this->operator);
        $this->assertContains('block_order:screen:index', $preview['resources']);
        $this->assertNotContains('block_order:screen:index:menu:__index__', $preview['resources']);
        $this->engine->apply(self::DOMAIN, $id, $this->operator);

        $this->assertSame(['맨 위', 'A'], $this->titles());
        $rows = $this->blocks->listPositionRows(self::DOMAIN, 'index');
        $this->assertSame($first, $rows[1]->rowId);
        $this->assertSame(1, (int) $rows[0]->row['is_active'], 'is_active 를 주지 않은 새 행은 보이는 행이다(저장 경로의 폼 기본값은 0).');
    }

    public function testRestoreUndoesTheWholeChangeSet(): void
    {
        $a = $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $b = $this->blocks->seed(self::DOMAIN, self::INDEX, 'B');
        $c = $this->blocks->seed(self::DOMAIN, self::INDEX, 'C');
        $p = $this->blocks->seed(self::DOMAIN, ['page_id' => 5], 'P');
        $before = $this->state();

        $id = $this->appliedChangeSet([
            $this->op('op_01', 'block.remove', ['row' => $b]),
            $this->op('op_02', 'block.update', ['row' => $a], ['row' => ['admin_title' => 'A2'], 'columns' => [['index' => 0, 'html_draft' => ['request' => 'r', 'html' => '<p>a2</p>', 'css' => '']]]]),
            $this->op('op_03', 'block.toggle', ['row' => $a], ['active' => false]),
            $this->op('op_04', 'block.move', ['row' => $c], ['place' => ['index' => 0]]),
            $this->op('op_05', 'block.add', ['slot' => self::INDEX], ['columns' => [$this->htmlColumn('<p>n</p>')]]),
            $this->op('op_06', 'block.move', ['row' => $p], ['slot' => self::INDEX, 'place' => ['after' => $c]]),
            $this->op('op_07', 'block.duplicate', ['row' => $c]),
        ]);
        $this->assertSame(['C', 'C', 'P', 'A2', ''], $this->titles());

        $this->engine->restore(self::DOMAIN, $id, $this->operator);

        $this->assertSame($before, $this->state(), '되살린 B 는 새 ID 를 받지만 순서·내용은 적용 전과 같다');
        $this->assertSame(ChangeSetRepository::STATUS_RESTORED, $this->changeSets->find(self::DOMAIN, $id)['status']);
        $this->assertSame($id, end($this->recorder->recorded)->correlationId);
    }

    public function testApplyIsRejectedWhenATouchedResourceChangedAfterPreview(): void
    {
        $a = $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $id = $this->engine->validate(self::DOMAIN, $this->plan([
            $this->op('op_01', 'block.update', ['row' => $a], ['row' => ['admin_title' => 'AI']]),
        ]), $this->operator)['change_set_id'];
        $this->engine->preview(self::DOMAIN, $id, $this->operator);

        $this->otherAdminRenames($a, '사람');

        $this->assertRejected(SiteEditErrorCode::RESOURCE_REVISION_CONFLICT, fn () => $this->engine->apply(self::DOMAIN, $id, $this->operator));
        $this->assertSame(['사람'], $this->titles());
        $this->assertSame(ChangeSetRepository::STATUS_PREVIEWED, $this->changeSets->find(self::DOMAIN, $id)['status']);
    }

    public function testRestoreIsRejectedWhenSomeoneEditedTheSameResourceAfterApply(): void
    {
        $a = $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $id = $this->appliedChangeSet([
            $this->op('op_01', 'block.update', ['row' => $a], ['row' => ['admin_title' => 'AI']]),
        ]);

        $this->otherAdminRenames($a, '사람');

        $this->assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->engine->restore(self::DOMAIN, $id, $this->operator));
        $this->assertSame(['사람'], $this->titles());
        $this->assertSame(ChangeSetRepository::STATUS_APPLIED, $this->changeSets->find(self::DOMAIN, $id)['status']);
    }

    public function testOverlappingChangeSetsAreRestoredFromTheLatest(): void
    {
        $a = $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $before = $this->state();
        $add = $this->appliedChangeSet([
            $this->op('op_01', 'block.add', ['slot' => self::INDEX], [
                'row' => ['admin_title' => '히어로'], 'columns' => [$this->htmlColumn('<p>1</p>')], 'place' => ['before' => $a],
            ]),
        ]);
        $hero = $this->blocks->listPositionRows(self::DOMAIN, 'index')[0]->rowId;
        $edit = $this->appliedChangeSet([$this->op('op_01', 'block.update', ['row' => $hero], ['row' => ['admin_title' => '히어로 2']])]);
        $more = $this->appliedChangeSet([
            $this->op('op_01', 'block.toggle', ['row' => $hero], ['active' => false]),
            $this->op('op_02', 'block.add', ['slot' => self::INDEX], ['columns' => [$this->htmlColumn('<p>2</p>')]]),
        ]);

        foreach ([$add, $edit] as $covered) {
            $this->assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->engine->restore(self::DOMAIN, $covered, $this->operator));
        }
        $this->engine->restore(self::DOMAIN, $more, $this->operator);
        $this->assertSame(['히어로 2', 'A'], $this->titles());
        $this->engine->restore(self::DOMAIN, $edit, $this->operator);
        $this->assertSame(['히어로', 'A'], $this->titles());
        $this->engine->restore(self::DOMAIN, $add, $this->operator);

        $this->assertSame($before, $this->state());
    }

    public function testRestoringALaterChangeSetDoesNotHideAnEditMadeInBetween(): void
    {
        $a = $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $first = $this->appliedChangeSet([$this->op('op_01', 'block.update', ['row' => $a], ['row' => ['admin_title' => 'AI 1']])]);
        $this->otherAdminRenames($a, '사람');
        $second = $this->appliedChangeSet([$this->op('op_01', 'block.update', ['row' => $a], ['row' => ['admin_title' => 'AI 2']])]);

        $this->engine->restore(self::DOMAIN, $second, $this->operator);

        $this->assertSame(['사람'], $this->titles());
        $this->assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->engine->restore(self::DOMAIN, $first, $this->operator));
        $this->assertSame(['사람'], $this->titles());
    }

    public function testChangeSetsBelowARecreatedRowStayLocked(): void
    {
        // 지웠다 되살린 행은 새 ID 를 받는다. 앞선 묶음은 옛 ID 를 가리키므로 계속 거절해야 한다.
        $a = $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $b = $this->blocks->seed(self::DOMAIN, self::INDEX, 'B');
        $edit = $this->appliedChangeSet([$this->op('op_01', 'block.update', ['row' => $a], ['row' => ['admin_title' => 'A2']])]);
        $move = $this->appliedChangeSet([$this->op('op_01', 'block.move', ['row' => $b], ['place' => ['index' => 0]])]);
        $remove = $this->appliedChangeSet([$this->op('op_01', 'block.remove', ['row' => $a])]);

        $this->engine->restore(self::DOMAIN, $remove, $this->operator);

        $this->assertSame(['B', 'A2'], $this->titles());
        foreach ([$edit, $move] as $covered) {
            $this->assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->engine->restore(self::DOMAIN, $covered, $this->operator));
        }
        $this->assertSame(['B', 'A2'], $this->titles());
    }

    public function testFailingOperationLeavesSiteAndChangeSetUntouched(): void
    {
        $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $id = $this->engine->validate(self::DOMAIN, $this->plan([
            $this->op('op_01', 'block.add', ['slot' => self::INDEX], ['columns' => [$this->htmlColumn('<p>n</p>')], 'place' => ['before' => 999]]),
        ]), $this->operator)['change_set_id'];

        $this->assertRejected(SiteEditErrorCode::TARGET_NOT_FOUND, fn () => $this->engine->preview(self::DOMAIN, $id, $this->operator));
        $this->assertSame(['A'], $this->titles());
        $this->assertSame(ChangeSetRepository::STATUS_VALIDATED, $this->changeSets->find(self::DOMAIN, $id)['status']);
    }

    public function testApplyNeedsPreviewAndSamePlanReusesChangeSet(): void
    {
        $a = $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $plan = $this->plan([$this->op('op_01', 'block.toggle', ['row' => $a], ['active' => false])]);
        $first = $this->engine->validate(self::DOMAIN, $plan, $this->operator);
        $again = $this->engine->validate(self::DOMAIN, $plan, $this->operator);

        $this->assertFalse($first['reused']);
        $this->assertTrue($again['reused']);
        $this->assertSame($first['change_set_id'], $again['change_set_id']);
        $this->assertRejected(SiteEditErrorCode::CHANGE_SET_STATE_INVALID, fn () => $this->engine->apply(self::DOMAIN, $first['change_set_id'], $this->operator));
        $this->assertRejected(SiteEditErrorCode::CHANGE_SET_NOT_FOUND, fn () => $this->engine->preview(8, $first['change_set_id'], $this->operator));
    }

    public function testIncludeRowsAreLockedForContentAndSuperOnlyForPlacement(): void
    {
        $include = $this->blocks->seed(self::DOMAIN, self::INDEX, 'INC', [['content_type' => 'include', 'content_config' => ['file' => 'x.php']]]);
        $other = $this->blocks->seed(self::DOMAIN, self::INDEX, 'B');
        $super = SiteEditActor::admin(1, true);

        $this->assertRejected(SiteEditErrorCode::PERMISSION_DENIED, fn () => $this->engine->validate(
            self::DOMAIN,
            $this->plan([$this->op('op_01', 'block.toggle', ['row' => $include], ['active' => false])]),
            $this->operator
        ));
        $this->assertRejected(SiteEditErrorCode::PERMISSION_DENIED, fn () => $this->engine->validate(
            self::DOMAIN,
            $this->plan([$this->op('op_01', 'block.update', ['row' => $include], ['row' => ['admin_title' => 'x']])]),
            $super
        ));

        $id = $this->engine->validate(self::DOMAIN, $this->plan([
            $this->op('op_01', 'block.move', ['row' => $include], ['place' => ['after' => $other]]),
            $this->op('op_02', 'block.remove', ['row' => $include]),
        ]), $super)['change_set_id'];
        $this->engine->preview(self::DOMAIN, $id, $super);
        $this->engine->apply(self::DOMAIN, $id, $super);
        $this->assertSame(['B'], $this->titles());

        $this->engine->restore(self::DOMAIN, $id, $super);
        $this->assertSame(['INC', 'B'], $this->titles(), '되돌리기는 원래 include 칸까지 되살린다');
    }

    public function testUnregisteredContentTypeCannotBeAdded(): void
    {
        $this->assertRejected(SiteEditErrorCode::CONTENT_REJECTED, fn () => $this->engine->validate(self::DOMAIN, $this->plan([
            $this->op('op_01', 'block.add', ['slot' => self::INDEX], ['columns' => [['content_type' => 'image', 'config' => []]]]),
        ]), $this->operator));
    }

    public function testPurgeRemovesExpiredPreviews(): void
    {
        $a = $this->blocks->seed(self::DOMAIN, self::INDEX, 'A');
        $id = $this->engine->validate(self::DOMAIN, $this->plan([$this->op('op_01', 'block.toggle', ['row' => $a], ['active' => false])]), $this->operator)['change_set_id'];
        $token = $this->engine->preview(self::DOMAIN, $id, $this->operator)['preview_token'];
        $this->db->execute('UPDATE site_edit_previews SET expires_at = ?', ['2000-01-01 00:00:00']);

        $this->assertNull($this->engine->previewState(self::DOMAIN, $token));
        $this->assertSame(1, $this->engine->purgeExpired()['previews']);
    }

    /** @param list<array<string,mixed>> $operations */
    private function appliedChangeSet(array $operations): string
    {
        $id = $this->engine->validate(self::DOMAIN, $this->plan($operations), $this->operator)['change_set_id'];
        $this->engine->preview(self::DOMAIN, $id, $this->operator);
        $this->engine->apply(self::DOMAIN, $id, $this->operator);
        return $id;
    }

    private function otherAdminRenames(int $rowId, string $title): void
    {
        $this->db->transaction(function () use ($rowId, $title): void {
            $context = SiteMutationContext::create(self::DOMAIN, SiteMutationContext::SOURCE_ADMIN);
            $row = $this->blocks->getRow(self::DOMAIN, $rowId);
            $this->blocks->updateRow(self::DOMAIN, $rowId, ['admin_title' => $title], null, $row->revision, $context);
            $this->recorder->record($context);
        });
    }

    /** @param list<array<string,mixed>> $operations @return array<string,mixed> */
    private function plan(array $operations): array
    {
        return ['schema_version' => 1, 'summary' => 'test', 'operations' => $operations];
    }

    /** @param array<string,mixed> $target @param array<string,mixed> $input @return array<string,mixed> */
    private function op(string $id, string $tool, array $target, array $input = []): array
    {
        return ['op_id' => $id, 'tool' => $tool, 'target' => $target, 'input' => $input];
    }

    /** @return array<string,mixed> */
    private function htmlColumn(string $html): array
    {
        return ['content_type' => 'html', 'html_draft' => ['request' => '블록', 'html' => $html, 'css' => '']];
    }

    /** @return list<string> 메인 화면 자리의 제목 순서 */
    private function titles(): array
    {
        return array_map(
            static fn ($row): string => (string) ($row->row['admin_title'] ?? ''),
            $this->blocks->listPositionRows(self::DOMAIN, 'index')
        );
    }

    /** @return array<string, list<array<string,mixed>>> 행 ID·revision·정렬값을 뺀 자리별 상태 */
    private function state(): array
    {
        $strip = static function ($row): array {
            $data = $row->row;
            unset($data['row_id'], $data['sort_order']);
            return ['row' => $data, 'columns' => $row->columns];
        };
        return [
            'index' => array_map($strip, $this->blocks->listPositionRows(self::DOMAIN, 'index')),
            'page5' => array_map($strip, $this->blocks->listPageRows(self::DOMAIN, 5)),
        ];
    }

    private function assertRejected(string $code, callable $work): void
    {
        try {
            $work();
        } catch (SiteEditorOperationRejectedException $e) {
            $this->assertSame($code, $e->errorCode, $e->getMessage());
            return;
        }
        $this->fail("{$code} 로 거절되어야 합니다.");
    }
}
