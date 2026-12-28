<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Fixture;

use Mublo\Contract\Block\BlockMutationInterface;
use Mublo\Contract\Block\BlockRestoreInterface;
use Mublo\Contract\Block\BlockRowSnapshot;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationFingerprint;
use Mublo\Core\Result\Result;
use Mublo\Infrastructure\Database\Database;

/**
 * 블록 저장 계약의 SQLite 구현 — BlockRowService 의 관찰 가능한 규칙만 흉내 낸다.
 *
 * - 새 행·옮긴 행은 자리 끝에 붙는다
 * - 수정은 revision 이 맞아야 하고, 맞으면 revision 이 1 오른다
 * - 일반 저장 경로는 include 칸을 거부하고, 복원 경로는 허용한다
 * - 바뀐 행(block_row:ID)과 자리 순서(block_order:...)를 변경 문맥에 기록한다(숨김은 순서를 기록하지 않음)
 */
final class SqliteBlockStore implements BlockMutationInterface, BlockRestoreInterface
{
    public function __construct(private readonly Database $db)
    {
    }

    /** 테스트 준비용 — 변경 기록 없이 행을 넣는다. @param list<array<string,mixed>> $columns */
    public function seed(int $domainId, array $slot, string $title, array $columns = [['content_type' => 'html', 'content_config' => ['html' => '<p>x</p>', 'css' => '']]]): int
    {
        return $this->insert($domainId, ['admin_title' => $title, 'is_active' => 1] + $this->slotFields($slot), $columns);
    }

    public function getRow(int $domainId, int $rowId): ?BlockRowSnapshot
    {
        $row = $this->db->selectOne('SELECT * FROM test_blocks WHERE row_id = ? AND domain_id = ?', [$rowId, $domainId]);
        return $row !== null ? $this->snapshot($row) : null;
    }

    public function listPositionRows(int $domainId, string $position, ?string $menuCode = null): array
    {
        $rows = $menuCode === null
            ? $this->db->select('SELECT * FROM test_blocks WHERE domain_id = ? AND page_id IS NULL AND position = ? AND position_menu IS NULL ORDER BY sort_order, row_id', [$domainId, $position])
            : $this->db->select('SELECT * FROM test_blocks WHERE domain_id = ? AND page_id IS NULL AND position = ? AND position_menu = ? ORDER BY sort_order, row_id', [$domainId, $position, $menuCode]);
        return array_map(fn (array $row): BlockRowSnapshot => $this->snapshot($row), $rows);
    }

    public function listPageRows(int $domainId, int $pageId): array
    {
        $rows = $this->db->select('SELECT * FROM test_blocks WHERE domain_id = ? AND page_id = ? ORDER BY sort_order, row_id', [$domainId, $pageId]);
        return array_map(fn (array $row): BlockRowSnapshot => $this->snapshot($row), $rows);
    }

    public function createRow(int $domainId, array $row, array $columns, ?SiteMutationContext $mutationContext = null): Result
    {
        // 실제 저장 경로(BlockRowService 폼 정규화)처럼 빠진 불린은 0 이다
        $row += ['is_active' => 0, 'dismissible' => 0];
        return $this->create($domainId, $row, $columns, false, $mutationContext);
    }

    public function restoreRow(int $domainId, array $row, array $columns, ?SiteMutationContext $mutationContext = null): Result
    {
        return $this->create($domainId, $row, $columns, true, $mutationContext);
    }

    public function updateRow(int $domainId, int $rowId, array $rowPatch, ?array $columns, int $expectedRevision, ?SiteMutationContext $mutationContext = null): Result
    {
        return $this->update($domainId, $rowId, $rowPatch, $columns, $expectedRevision, false, $mutationContext);
    }

    public function restoreRowContent(int $domainId, int $rowId, array $rowPatch, array $columns, int $expectedRevision, ?SiteMutationContext $mutationContext = null): Result
    {
        return $this->update($domainId, $rowId, $rowPatch, $columns, $expectedRevision, true, $mutationContext);
    }

    public function setRowActive(int $domainId, int $rowId, bool $active, ?SiteMutationContext $mutationContext = null): Result
    {
        $row = $this->getRow($domainId, $rowId);
        if ($row === null) {
            return Result::failure('행을 찾을 수 없습니다.');
        }
        $data = $row->row;
        $data['is_active'] = $active ? 1 : 0;
        $this->db->execute('UPDATE test_blocks SET row_json = ?, revision = revision + 1 WHERE row_id = ?', [json_encode($data), $rowId]);
        $this->recordRow($domainId, $rowId, $mutationContext);
        return Result::success();
    }

    public function moveRow(int $domainId, int $rowId, ?string $targetPosition, ?int $targetPageId, ?SiteMutationContext $mutationContext = null): Result
    {
        $row = $this->getRow($domainId, $rowId);
        if ($row === null) {
            return Result::failure('이동할 행을 찾을 수 없습니다.');
        }
        $oldSlot = $this->slotOf($row);
        $menu = $row->row['position_menu'] ?? null;
        $slot = $targetPageId !== null ? ['page_id' => $targetPageId] : ['position' => $targetPosition, 'menu' => $menu];
        $fields = $this->slotFields($slot);
        $data = array_replace($row->row, $fields);
        $this->db->execute(
            'UPDATE test_blocks SET page_id = ?, position = ?, position_menu = ?, sort_order = ?, row_json = ?, revision = revision + 1 WHERE row_id = ?',
            [$fields['page_id'], $fields['position'], $fields['position_menu'], $this->nextOrder($domainId, $slot), json_encode($data), $rowId]
        );
        $this->recordRow($domainId, $rowId, $mutationContext);
        $this->recordSlot($domainId, $oldSlot, $mutationContext);
        $this->recordSlot($domainId, $slot, $mutationContext);
        return Result::success();
    }

    public function reorderRows(int $domainId, array $orderedRowIds, ?SiteMutationContext $mutationContext = null): Result
    {
        $first = $this->getRow($domainId, (int) ($orderedRowIds[0] ?? 0));
        if ($first === null) {
            return Result::failure('정렬할 행을 찾을 수 없습니다.');
        }
        $slot = $this->slotOf($first);
        $current = array_map(static fn (BlockRowSnapshot $r): int => $r->rowId, $this->rowsOf($domainId, $slot));
        $a = $current;
        $b = array_map('intval', $orderedRowIds);
        sort($a);
        sort($b);
        if ($a !== $b) {
            return Result::failure('같은 슬롯의 모든 행을 중복 없이 지정해야 합니다.');
        }
        foreach (array_values($orderedRowIds) as $i => $id) {
            $this->db->execute('UPDATE test_blocks SET sort_order = ? WHERE row_id = ?', [$i, (int) $id]);
        }
        $this->recordSlot($domainId, $slot, $mutationContext);
        return Result::success();
    }

    public function removeRow(int $domainId, int $rowId, ?SiteMutationContext $mutationContext = null): Result
    {
        $row = $this->getRow($domainId, $rowId);
        if ($row === null) {
            return Result::failure('행을 찾을 수 없습니다.');
        }
        $this->db->execute('DELETE FROM test_blocks WHERE row_id = ?', [$rowId]);
        $mutationContext?->changed('block_row:' . $rowId, 'block', SiteMutationFingerprint::hash(['deleted' => true, 'row_id' => $rowId]));
        $this->recordSlot($domainId, $this->slotOf($row), $mutationContext);
        return Result::success();
    }

    /** @param array<string,mixed> $row @param list<array<string,mixed>> $columns */
    private function create(int $domainId, array $row, array $columns, bool $restore, ?SiteMutationContext $context): Result
    {
        if (!$restore && $this->hasInclude($columns)) {
            return Result::failure('include 칸은 이 저장 경로에서 쓸 수 없습니다.');
        }
        $id = $this->insert($domainId, $row, $columns);
        $this->recordRow($domainId, $id, $context);
        $this->recordSlot($domainId, $this->slotOf($this->getRow($domainId, $id)), $context);
        return Result::success('created', ['row_id' => $id]);
    }

    /** @param array<string,mixed> $patch @param list<array<string,mixed>>|null $columns */
    private function update(int $domainId, int $rowId, array $patch, ?array $columns, int $expected, bool $restore, ?SiteMutationContext $context): Result
    {
        $row = $this->getRow($domainId, $rowId);
        if ($row === null) {
            return Result::failure('행을 찾을 수 없습니다.');
        }
        if ($row->revision !== $expected) {
            return Result::failure('다른 운영자가 먼저 이 행을 수정했습니다.');
        }
        $columns ??= $row->columns;
        if (!$restore && $this->hasInclude($columns)) {
            return Result::failure('include 칸은 이 저장 경로에서 쓸 수 없습니다.');
        }
        unset($patch['page_id'], $patch['position'], $patch['position_menu']);
        $data = array_replace($row->row, $patch);
        $this->db->execute('UPDATE test_blocks SET row_json = ?, columns_json = ?, revision = revision + 1 WHERE row_id = ?', [
            json_encode($data), json_encode(array_values($columns)), $rowId,
        ]);
        $this->recordRow($domainId, $rowId, $context);
        $this->recordSlot($domainId, $this->slotOf($row), $context);
        return Result::success();
    }

    /** @param array<string,mixed> $row @param list<array<string,mixed>> $columns */
    private function insert(int $domainId, array $row, array $columns): int
    {
        $slot = isset($row['page_id']) && $row['page_id'] !== null
            ? ['page_id' => (int) $row['page_id']]
            : ['position' => (string) $row['position'], 'menu' => $row['position_menu'] ?? null];
        $fields = $this->slotFields($slot);
        $data = array_replace($row, $fields);
        unset($data['row_id'], $data['sort_order']);
        $this->db->execute(
            'INSERT INTO test_blocks (domain_id, page_id, position, position_menu, sort_order, revision, row_json, columns_json) VALUES (?, ?, ?, ?, ?, 1, ?, ?)',
            [$domainId, $fields['page_id'], $fields['position'], $fields['position_menu'], $this->nextOrder($domainId, $slot), json_encode($data), json_encode(array_values($columns))]
        );
        return (int) $this->db->getPdo()->lastInsertId();
    }

    /** @param array<string,mixed> $row */
    private function snapshot(array $row): BlockRowSnapshot
    {
        $data = json_decode((string) $row['row_json'], true);
        $data['row_id'] = (int) $row['row_id'];
        $data['page_id'] = $row['page_id'] !== null ? (int) $row['page_id'] : null;
        $data['position'] = $row['position'];
        $data['position_menu'] = $row['position_menu'];
        $data['sort_order'] = (int) $row['sort_order'];
        return new BlockRowSnapshot((int) $row['row_id'], (int) $row['domain_id'], (int) $row['revision'], $data, json_decode((string) $row['columns_json'], true));
    }

    /** @return array{page_id?:int,position?:string,menu?:?string} */
    private function slotOf(?BlockRowSnapshot $row): array
    {
        if ($row === null) {
            throw new \LogicException('row missing');
        }
        return $row->row['page_id'] !== null
            ? ['page_id' => (int) $row->row['page_id']]
            : ['position' => (string) $row->row['position'], 'menu' => $row->row['position_menu']];
    }

    /** @param array<string,mixed> $slot @return array{page_id:?int,position:?string,position_menu:?string} */
    private function slotFields(array $slot): array
    {
        return isset($slot['page_id'])
            ? ['page_id' => (int) $slot['page_id'], 'position' => null, 'position_menu' => null]
            // 실제 저장 경로처럼 index(메인 화면 본문)는 메뉴 범위를 비운다
            : ['page_id' => null, 'position' => (string) $slot['position'], 'position_menu' => $slot['position'] === 'index' ? null : ($slot['menu'] ?? null)];
    }

    /** @param array<string,mixed> $slot @return list<BlockRowSnapshot> */
    private function rowsOf(int $domainId, array $slot): array
    {
        return isset($slot['page_id'])
            ? $this->listPageRows($domainId, (int) $slot['page_id'])
            : $this->listPositionRows($domainId, (string) $slot['position'], $slot['menu'] ?? null);
    }

    /** @param array<string,mixed> $slot */
    private function nextOrder(int $domainId, array $slot): int
    {
        $rows = $this->rowsOf($domainId, $slot);
        return $rows === [] ? 0 : max(array_map(static fn (BlockRowSnapshot $r): int => (int) $r->row['sort_order'], $rows)) + 1;
    }

    private function recordRow(int $domainId, int $rowId, ?SiteMutationContext $context): void
    {
        $row = $this->getRow($domainId, $rowId);
        $context?->changed('block_row:' . $rowId, 'block', SiteMutationFingerprint::hash($row === null ? [] : [
            // 실제 저장 경로처럼 수정할 때마다 오르는 revision 이 지문에 들어간다 — 내용이 같아져도 지문은 다르다.
            'row' => ['revision_no' => $row->revision] + $row->row,
            'columns' => $row->columns,
        ]));
    }

    /** @param array<string,mixed> $slot */
    private function recordSlot(int $domainId, array $slot, ?SiteMutationContext $context): void
    {
        if ($context === null) {
            return;
        }
        $id = isset($slot['page_id'])
            ? 'block_order:page:' . $slot['page_id']
            : 'block_order:screen:' . $slot['position'] . (($slot['menu'] ?? null) !== null ? ':menu:' . rawurlencode((string) $slot['menu']) : '');
        $context->changed($id, 'block_order', SiteMutationFingerprint::hash(array_map(
            static fn (BlockRowSnapshot $r): int => $r->rowId,
            $this->rowsOf($domainId, $slot)
        )));
    }

    /** @param list<array<string,mixed>> $columns */
    private function hasInclude(array $columns): bool
    {
        foreach ($columns as $column) {
            if (($column['content_type'] ?? null) === 'include') {
                return true;
            }
        }
        return false;
    }
}
