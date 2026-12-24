<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Block;

use Mublo\Contract\Block\BlockMutationInterface;
use Mublo\Contract\Block\BlockRestoreInterface;
use Mublo\Contract\Block\BlockRowSnapshot;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Core\Result\Result;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * block·block_order 자원을 변경 묶음 적용 전 상태로 되돌린다.
 *
 * 엔진은 행(단계 0)을 먼저, 자리 순서(단계 10)를 나중에 되돌린다. 지워진 행을 되살리면 새 행 ID 를
 * 받으므로 행 단계 결과의 row_id_map 으로 자리 순서의 옛 ID 를 새 ID 로 바꿔 맞춘다.
 */
final class BlockResourceRestoreHandler implements SiteEditorResourceRestoreHandlerInterface
{
    public function __construct(
        private readonly BlockMutationInterface $blocks,
        private readonly BlockRestoreInterface $restore
    ) {
    }

    public function supportsResource(string $resourceType): bool
    {
        return $resourceType === 'block' || $resourceType === 'block_order';
    }

    public function validateRestore(array $snapshot, SiteEditContext $context): array
    {
        $type = $snapshot['resource_type'] ?? null;
        $valid = $type === 'block'
            ? is_int($snapshot['row_id'] ?? null) && array_key_exists('before', $snapshot)
                && ($snapshot['before'] === null || $this->isRowState($snapshot['before']))
            : is_array($snapshot['slot'] ?? null) && is_array($snapshot['before']['row_ids'] ?? null);
        if (!$valid) {
            throw SiteEditRejection::of(
                SiteEditErrorCode::OPERATION_INVALID,
                '되돌리기 기록이 손상되었습니다.',
                (string) ($snapshot['resource_id'] ?? '')
            );
        }
        return $snapshot;
    }

    public function restore(array $snapshot, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Block restore must run inside a site mutation context.');
        }
        if (($snapshot['after_fingerprint'] ?? null) === null) {
            // 적용 때 저장 경로가 실제로 바꾸지 않은 자원이다. 그 뒤 다른 사람이 바꿨더라도 건드리지 않는다.
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        return $snapshot['resource_type'] === 'block'
            ? $this->restoreRow($context->domainId, $mutation, (int) $snapshot['row_id'], $snapshot['before'])
            : $this->restoreOrder($context, $mutation, BlockSlot::fromInput($snapshot['slot']), $snapshot['before']['row_ids']);
    }

    /** @param array{row_id:int,revision:int,row:array<string,mixed>,columns:list<array<string,mixed>>}|null $before */
    private function restoreRow(int $domainId, SiteMutationContext $mutation, int $rowId, ?array $before): SiteEditorOperationResult
    {
        $current = $this->blocks->getRow($domainId, $rowId);

        if ($before === null) {
            // 이 묶음이 만든 행 — 지운다.
            if ($current !== null) {
                $this->ensure($this->blocks->removeRow($domainId, $rowId, $mutation), 'block_row:' . $rowId);
            }
            return new SiteEditorOperationResult(['row_id_map' => []]);
        }

        $columns = $this->withoutIds($before['columns']);
        if ($current === null) {
            // 이 묶음이 지운 행 — 되살린다. 새 행 ID 를 받는다.
            $result = $this->restore->restoreRow($domainId, $before['row'], $columns, $mutation);
            $this->ensure($result, 'block_row:' . $rowId);
            $newId = (int) $result->get('row_id', 0);
            if ($newId <= 0) {
                throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, '되살린 블록 행 ID 를 받지 못했습니다.', 'block_row:' . $rowId);
            }
            return new SiteEditorOperationResult(['row_id_map' => [$rowId => $newId]]);
        }

        $beforeSlot = BlockSlot::ofRow(new BlockRowSnapshot($rowId, $domainId, $before['revision'], $before['row'], $before['columns']));
        if (!$beforeSlot->equals(BlockSlot::ofRow($current))) {
            $this->ensure(
                $this->blocks->moveRow($domainId, $rowId, $beforeSlot->position, $beforeSlot->pageId, $mutation),
                'block_row:' . $rowId
            );
            $current = $this->blocks->getRow($domainId, $rowId) ?? $current;
        }
        $this->ensure(
            $this->restore->restoreRowContent($domainId, $rowId, $before['row'], $columns, $current->revision, $mutation),
            'block_row:' . $rowId
        );
        return new SiteEditorOperationResult(['row_id_map' => []]);
    }

    /** @param list<int> $beforeIds */
    private function restoreOrder(SiteEditContext $context, SiteMutationContext $mutation, BlockSlot $slot, array $beforeIds): SiteEditorOperationResult
    {
        $domainId = $context->domainId;
        $map = [];
        foreach ($context->priorResults as $result) {
            foreach (is_array($result['row_id_map'] ?? null) ? $result['row_id_map'] : [] as $old => $new) {
                $map[(int) $old] = (int) $new;
            }
        }
        $rows = $slot->pageId !== null
            ? $this->blocks->listPageRows($domainId, $slot->pageId)
            : $this->blocks->listPositionRows($domainId, (string) $slot->position, $slot->menu);
        $current = array_map(static fn (BlockRowSnapshot $row): int => $row->rowId, array_values($rows));
        if ($current === []) {
            return new SiteEditorOperationResult(['reordered' => false]);
        }

        $desired = [];
        foreach ($beforeIds as $id) {
            $id = $map[(int) $id] ?? (int) $id;
            if (in_array($id, $current, true) && !in_array($id, $desired, true)) {
                $desired[] = $id;
            }
        }
        foreach ($current as $id) {
            if (!in_array($id, $desired, true)) {
                $desired[] = $id;
            }
        }
        if ($desired === $current) {
            return new SiteEditorOperationResult(['reordered' => false]);
        }
        $this->ensure($this->blocks->reorderRows($domainId, $desired, $mutation), $slot->resourceId());
        return new SiteEditorOperationResult(['reordered' => true]);
    }

    /**
     * 되살릴 때 옛 칸·콘텐츠 ID 를 쓰지 않는다(저장 경로가 새 ID 를 발급한다).
     *
     * @param list<array<string, mixed>> $columns
     * @return list<array<string, mixed>>
     */
    private function withoutIds(array $columns): array
    {
        $clean = [];
        foreach ($columns as $column) {
            unset($column['column_id'], $column['row_id'], $column['domain_id'], $column['created_at'], $column['updated_at']);
            foreach (is_array($column['contents'] ?? null) ? $column['contents'] : [] as $i => $content) {
                unset($content['content_id'], $content['column_id'], $content['domain_id']);
                $column['contents'][$i] = $content;
            }
            $clean[] = $column;
        }
        return $clean;
    }

    private function isRowState(mixed $state): bool
    {
        return is_array($state)
            && is_int($state['row_id'] ?? null)
            && is_int($state['revision'] ?? null)
            && is_array($state['row'] ?? null)
            && is_array($state['columns'] ?? null);
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function ensure(Result $result, string $resourceId): void
    {
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage(), $resourceId);
        }
    }
}
