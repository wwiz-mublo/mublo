<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Block;

use Mublo\Contract\Block\BlockMutationInterface;
use Mublo\Contract\Block\BlockRowSnapshot;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Core\Result\Result;
use Mublo\Service\SiteEditor\ReferenceResolver;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * block.* 도구 — 블록 행을 추가·수정·이동·숨김·삭제·복제한다.
 *
 * 저장은 모두 {@see BlockMutationInterface} 로 한다. 미리보기는 엔진이 롤백되는 트랜잭션 안에서
 * 같은 코드를 돌리므로 preview() 와 apply() 가 같다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | block.add | {slot} | {row?, columns, place?} |
 * | block.update | {row} | {row?, columns?: [{index, ...}]} |
 * | block.move | {row} | {slot?, place?} |
 * | block.toggle | {row} | {active} |
 * | block.remove | {row} | {} |
 * | block.duplicate | {row} | {slot?, place?} |
 *
 * place: {"before": 행ID} | {"after": 행ID} | {"index": 0부터} — 없으면 자리의 끝.
 *
 * include 블록: 내용은 누구도 바꿀 수 없고(추가·수정·복제 불가), 이동·숨김·삭제는 최고관리자만.
 */
final class BlockOperationHandler implements SiteEditorOperationHandlerInterface
{
    public const TOOLS = ['block.add', 'block.update', 'block.move', 'block.toggle', 'block.remove', 'block.duplicate'];

    /** 변경안이 바꿀 수 있는 행 필드. 자리(page_id·position)는 slot 으로만 정한다. */
    private const ROW_FIELDS = [
        'section_id', 'admin_title', 'width_type', 'column_count', 'column_margin', 'column_width_unit',
        'pc_height', 'mobile_height', 'pc_margin', 'mobile_margin', 'pc_padding', 'mobile_padding',
        'background_config', 'is_active', 'dismissible', 'dismiss_hours',
    ];

    private const INPUT_KEYS = [
        'block.add' => ['row', 'columns', 'place'],
        'block.update' => ['row', 'columns'],
        'block.move' => ['slot', 'place'],
        'block.toggle' => ['active'],
        'block.remove' => [],
        'block.duplicate' => ['slot', 'place'],
    ];

    public function __construct(
        private readonly BlockMutationInterface $blocks,
        private readonly BlockColumnBuilder $columns
    ) {
    }

    /**
     * 자리 형식을 본다. 같은 변경안의 page.add 가 만든 페이지({"page_id": {"$ref": ...}})는 실행 단계에서 확인한다.
     *
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private static function assertSlot(mixed $slot): void
    {
        if (is_array($slot) && array_keys($slot) === ['page_id'] && is_array($slot['page_id'])
            && ReferenceResolver::containsReference($slot['page_id'])) {
            return;
        }
        BlockSlot::fromInput($slot);
    }

    public function supports(string $tool, array $operation, SiteEditContext $context): bool
    {
        return in_array($tool, self::TOOLS, true);
    }

    public function priority(): int
    {
        return 0;
    }

    public function validate(array $operation, SiteEditContext $context): array
    {
        $tool = (string) $operation['tool'];
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];
        if (array_diff(array_keys($input), self::INPUT_KEYS[$tool]) !== []) {
            throw $this->invalid("{$tool} 의 input 에 쓸 수 없는 항목이 있습니다.");
        }

        if ($tool === 'block.add') {
            if (array_diff(array_keys($target), ['slot']) !== []) {
                throw $this->invalid('block.add 의 target 은 {slot} 입니다.');
            }
            self::assertSlot($target['slot'] ?? null);
        } else {
            if (array_diff(array_keys($target), ['row']) !== []) {
                throw $this->invalid("{$tool} 의 target 은 {row} 입니다.");
            }
            if (!ReferenceResolver::containsReference($target['row'] ?? null)) {
                // 앞선 operation 이 만든 행은 실행 단계에서 확인한다.
                $row = $this->rowOf($context->domainId, $target['row'] ?? null);
                $this->assertIncludeRule($tool, $row, $context);
            }
        }

        if (array_key_exists('row', $input)) {
            $this->rowPatch($input['row']);
        }
        if (array_key_exists('slot', $input)) {
            self::assertSlot($input['slot']);
        }
        if (array_key_exists('place', $input) && !ReferenceResolver::containsReference($input['place'])) {
            $this->assertPlace($input['place']);
        }
        if ($tool === 'block.add') {
            $columns = $input['columns'] ?? null;
            if (!is_array($columns) || !array_is_list($columns) || $columns === [] || count($columns) > BlockColumnBuilder::MAX_COLUMNS) {
                throw $this->invalid('block.add 의 columns 는 1~4개 목록이어야 합니다.');
            }
            foreach ($columns as $spec) {
                $this->columns->assertSpec($context->domainId, $spec, false);
            }
        }
        if ($tool === 'block.update' && array_key_exists('columns', $input)) {
            $columns = $input['columns'];
            if (!is_array($columns) || !array_is_list($columns) || $columns === []) {
                throw $this->invalid('block.update 의 columns 는 고칠 칸 목록이어야 합니다.');
            }
            $seen = [];
            foreach ($columns as $spec) {
                $this->columns->assertSpec($context->domainId, $spec, true);
                if (isset($seen[$spec['index']])) {
                    throw $this->invalid('같은 칸을 두 번 고칠 수 없습니다.');
                }
                $seen[$spec['index']] = true;
            }
        }
        if ($tool === 'block.update' && !array_key_exists('row', $input) && !array_key_exists('columns', $input)) {
            throw $this->invalid('block.update 에는 row 나 columns 중 하나가 필요합니다.');
        }
        if ($tool === 'block.toggle' && !is_bool($input['active'] ?? null)) {
            throw $this->invalid('block.toggle 의 active 는 true/false 입니다.');
        }
        if ($tool === 'block.move' && !array_key_exists('slot', $input) && !array_key_exists('place', $input)) {
            throw $this->invalid('block.move 에는 slot 이나 place 가 필요합니다.');
        }

        return $operation;
    }

    public function preview(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        // 엔진이 롤백되는 트랜잭션 안에서 부른다 — 적용과 같은 코드를 지나야 미리보기와 결과가 어긋나지 않는다.
        return $this->apply($operation, $context);
    }

    public function apply(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('block.* operations must run inside a site mutation context.');
        }
        $operation = $this->validate($operation, $context);
        $input = (array) $operation['input'];
        $scopeKey = $context->changeSetId . ':' . count($context->priorResults);

        return match ($operation['tool']) {
            'block.add' => $this->add($context, $mutation, BlockSlot::fromInput($operation['target']['slot']), $input, $scopeKey),
            'block.update' => $this->update($context, $mutation, $this->rowOf($context->domainId, $operation['target']['row']), $input, $scopeKey),
            'block.move' => $this->move($context, $mutation, $this->rowOf($context->domainId, $operation['target']['row']), $input),
            'block.toggle' => $this->toggle($context, $mutation, $this->rowOf($context->domainId, $operation['target']['row']), (bool) $input['active']),
            'block.remove' => $this->remove($context, $mutation, $this->rowOf($context->domainId, $operation['target']['row'])),
            'block.duplicate' => $this->duplicate($context, $mutation, $this->rowOf($context->domainId, $operation['target']['row']), $input),
            default => throw SiteEditRejection::of(SiteEditErrorCode::TOOL_NOT_SUPPORTED, '지원하지 않는 블록 도구입니다.'),
        };
    }

    /** @param array<string, mixed> $input */
    private function add(SiteEditContext $context, SiteMutationContext $mutation, BlockSlot $slot, array $input, string $scopeKey): SiteEditorOperationResult
    {
        $domainId = $context->domainId;
        $slotBefore = $this->slotIds($domainId, $slot);
        $specs = (array) $input['columns'];
        $columns = [];
        $warnings = [];
        foreach (array_values($specs) as $index => $spec) {
            $columns[] = $this->columns->build($domainId, $scopeKey . ':' . $index, $spec, $index, $warnings);
        }
        // 칸 수와 자리는 변경안의 row 값보다 우선한다. 저장 경로의 폼 정규화는 빠진 불린을 0 으로
        // 채우므로, 변경안이 말하지 않으면 보이는 행(is_active 1)으로 만든다.
        $row = ['column_count' => count($columns)] + $slot->rowFields() + $this->rowPatch($input['row'] ?? []) + ['is_active' => 1];
        $rowId = $this->createdRowId($this->blocks->createRow($domainId, $row, $columns, $mutation));
        $this->place($domainId, $mutation, $slot, $rowId, $input['place'] ?? null);

        return $this->result(['row_id' => $rowId], [
            $this->rowChange($domainId, $rowId, null),
            $this->slotChange($domainId, $slot, $slotBefore),
        ], $warnings);
    }

    /** @param array<string, mixed> $input */
    private function update(SiteEditContext $context, SiteMutationContext $mutation, BlockRowSnapshot $row, array $input, string $scopeKey): SiteEditorOperationResult
    {
        $domainId = $context->domainId;
        $this->assertIncludeRule('block.update', $row, $context);
        $columns = null;
        $warnings = [];
        if (array_key_exists('columns', $input)) {
            $columns = array_values($row->columns);
            foreach ((array) $input['columns'] as $spec) {
                $index = (int) $spec['index'];
                if (!isset($columns[$index])) {
                    throw $this->invalid("{$index}번 칸이 없습니다.");
                }
                $columns[$index] = $this->columns->patch($domainId, $scopeKey . ':' . $row->rowId . ':' . $index, $columns[$index], $spec, $warnings);
            }
        }
        $this->ensure($this->blocks->updateRow(
            $domainId,
            $row->rowId,
            $this->rowPatch($input['row'] ?? []),
            $columns,
            $row->revision,
            $mutation
        ));

        return $this->result(['row_id' => $row->rowId], [
            $this->rowChange($domainId, $row->rowId, $row),
            $this->slotChange($domainId, BlockSlot::ofRow($row), $this->slotIds($domainId, BlockSlot::ofRow($row))),
        ], $warnings);
    }

    /** @param array<string, mixed> $input */
    private function move(SiteEditContext $context, SiteMutationContext $mutation, BlockRowSnapshot $row, array $input): SiteEditorOperationResult
    {
        $domainId = $context->domainId;
        $this->assertIncludeRule('block.move', $row, $context);
        $from = BlockSlot::ofRow($row);
        $to = array_key_exists('slot', $input) ? BlockSlot::fromInput($input['slot']) : $from;
        $fromBefore = $this->slotIds($domainId, $from);
        $toBefore = $from->equals($to) ? $fromBefore : $this->slotIds($domainId, $to);

        if (!$from->equals($to)) {
            if ($to->pageId === null && $to->menu !== $from->menu) {
                // 저장 경로(moveRow)가 메뉴 범위를 옮기지 않는다. 범위가 다른 위치로 옮기면 엉뚱한 메뉴에 붙는다.
                throw $this->invalid('메뉴 범위가 다른 위치로는 블록을 옮길 수 없습니다.');
            }
            $this->ensure($this->blocks->moveRow($domainId, $row->rowId, $to->position, $to->pageId, $mutation));
        }
        $this->place($domainId, $mutation, $to, $row->rowId, $input['place'] ?? null);

        $changes = [$this->rowChange($domainId, $row->rowId, $row), $this->slotChange($domainId, $from, $fromBefore)];
        if (!$from->equals($to)) {
            $changes[] = $this->slotChange($domainId, $to, $toBefore);
        }
        return $this->result(['row_id' => $row->rowId], $changes);
    }

    private function toggle(SiteEditContext $context, SiteMutationContext $mutation, BlockRowSnapshot $row, bool $active): SiteEditorOperationResult
    {
        $domainId = $context->domainId;
        $this->assertIncludeRule('block.toggle', $row, $context);
        $slot = BlockSlot::ofRow($row);
        $slotBefore = $this->slotIds($domainId, $slot);
        if ((bool) ($row->row['is_active'] ?? true) !== $active) {
            $this->ensure($this->blocks->setRowActive($domainId, $row->rowId, $active, $mutation));
        }
        return $this->result(['row_id' => $row->rowId], [
            $this->rowChange($domainId, $row->rowId, $row),
            $this->slotChange($domainId, $slot, $slotBefore),
        ]);
    }

    private function remove(SiteEditContext $context, SiteMutationContext $mutation, BlockRowSnapshot $row): SiteEditorOperationResult
    {
        $domainId = $context->domainId;
        $this->assertIncludeRule('block.remove', $row, $context);
        $slot = BlockSlot::ofRow($row);
        $slotBefore = $this->slotIds($domainId, $slot);
        $this->ensure($this->blocks->removeRow($domainId, $row->rowId, $mutation));
        return $this->result(['row_id' => $row->rowId], [
            $this->rowChange($domainId, $row->rowId, $row),
            $this->slotChange($domainId, $slot, $slotBefore),
        ]);
    }

    /** @param array<string, mixed> $input */
    private function duplicate(SiteEditContext $context, SiteMutationContext $mutation, BlockRowSnapshot $row, array $input): SiteEditorOperationResult
    {
        $domainId = $context->domainId;
        $this->assertIncludeRule('block.duplicate', $row, $context);
        $from = BlockSlot::ofRow($row);
        $to = array_key_exists('slot', $input) ? BlockSlot::fromInput($input['slot']) : $from;
        $slotBefore = $this->slotIds($domainId, $to);
        $copy = array_intersect_key($row->row, array_flip(self::ROW_FIELDS));
        $columns = array_map(static function (array $column): array {
            unset($column['column_id'], $column['row_id'], $column['domain_id'], $column['created_at'], $column['updated_at']);
            foreach (is_array($column['contents'] ?? null) ? $column['contents'] : [] as $i => $content) {
                unset($content['content_id'], $content['column_id'], $content['domain_id']);
                $column['contents'][$i] = $content;
            }
            return $column;
        }, array_values($row->columns));
        $newId = $this->createdRowId($this->blocks->createRow($domainId, $to->rowFields() + $copy, $columns, $mutation));
        $place = $input['place'] ?? ($from->equals($to) ? ['after' => $row->rowId] : null);
        $this->place($domainId, $mutation, $to, $newId, $place);

        return $this->result(['row_id' => $newId], [
            $this->rowChange($domainId, $newId, null),
            $this->slotChange($domainId, $to, $slotBefore),
        ]);
    }

    /**
     * 행을 자리 안의 원하는 위치로 옮긴다. 저장 경로는 새 행·옮긴 행을 끝에 붙이므로 그 뒤 순서를 다시 매긴다.
     */
    private function place(int $domainId, SiteMutationContext $mutation, BlockSlot $slot, int $rowId, mixed $place): void
    {
        if ($place === null) {
            return;
        }
        $this->assertPlace($place);
        $ids = $this->slotIds($domainId, $slot);
        $others = array_values(array_filter($ids, static fn (int $id): bool => $id !== $rowId));
        if (array_key_exists('index', $place)) {
            $at = max(0, min((int) $place['index'], count($others)));
        } else {
            $anchor = (int) ($place['before'] ?? $place['after']);
            $found = array_search($anchor, $others, true);
            if ($found === false) {
                throw SiteEditRejection::of(SiteEditErrorCode::TARGET_NOT_FOUND, "기준 행 {$anchor} 이 같은 자리에 없습니다.", 'block_row:' . $anchor);
            }
            $at = array_key_exists('before', $place) ? $found : $found + 1;
        }
        array_splice($others, $at, 0, [$rowId]);
        if ($others !== $ids) {
            $this->ensure($this->blocks->reorderRows($domainId, $others, $mutation));
        }
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function assertPlace(mixed $place): void
    {
        $valid = is_array($place) && count($place) === 1 && (
            (array_key_exists('before', $place) && is_int($place['before']) && $place['before'] > 0)
            || (array_key_exists('after', $place) && is_int($place['after']) && $place['after'] > 0)
            || (array_key_exists('index', $place) && is_int($place['index']) && $place['index'] >= 0)
        );
        if (!$valid) {
            throw $this->invalid('place 는 {"before": 행ID}, {"after": 행ID}, {"index": 0부터} 중 하나입니다.');
        }
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function assertIncludeRule(string $tool, BlockRowSnapshot $row, SiteEditContext $context): void
    {
        $hasInclude = false;
        foreach ($row->columns as $column) {
            if (is_array($column) && BlockColumnBuilder::isInclude($column)) {
                $hasInclude = true;
                break;
            }
        }
        if (!$hasInclude) {
            return;
        }
        if (in_array($tool, ['block.update', 'block.duplicate'], true)) {
            throw SiteEditRejection::of(
                SiteEditErrorCode::PERMISSION_DENIED,
                'PHP 파일 포함(include) 블록은 사이트 편집으로 고치거나 복제할 수 없습니다.',
                'block_row:' . $row->rowId
            );
        }
        if (!(bool) ($context->snapshot['actor']['is_super'] ?? false)) {
            throw SiteEditRejection::of(
                SiteEditErrorCode::PERMISSION_DENIED,
                'PHP 파일 포함(include) 블록은 최고관리자만 옮기거나 숨기거나 지울 수 있습니다.',
                'block_row:' . $row->rowId
            );
        }
    }

    /**
     * @return array<string, mixed>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function rowPatch(mixed $patch): array
    {
        if (!is_array($patch) || ($patch !== [] && array_is_list($patch))) {
            throw $this->invalid('row 는 객체여야 합니다.');
        }
        $unknown = array_diff(array_keys($patch), self::ROW_FIELDS);
        if ($unknown !== []) {
            throw $this->invalid('row 에 바꿀 수 없는 필드가 있습니다: ' . implode(', ', $unknown));
        }
        foreach ($patch as $field => $value) {
            if (!is_scalar($value) && $value !== null && !($field === 'background_config' && is_array($value))) {
                throw $this->invalid("row.{$field} 값이 올바르지 않습니다.");
            }
        }
        return $patch;
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function rowOf(int $domainId, mixed $rowId): BlockRowSnapshot
    {
        if (!is_int($rowId) || $rowId <= 0) {
            throw $this->invalid('row 는 행 ID(양의 정수)나 앞선 결과 참조여야 합니다.');
        }
        $row = $this->blocks->getRow($domainId, $rowId);
        if ($row === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::TARGET_NOT_FOUND, "블록 행 {$rowId} 을 찾을 수 없습니다.", 'block_row:' . $rowId);
        }
        return $row;
    }

    /** @return list<int> */
    private function slotIds(int $domainId, BlockSlot $slot): array
    {
        return array_map(static fn (BlockRowSnapshot $row): int => $row->rowId, $this->slotRows($domainId, $slot));
    }

    /** @return list<BlockRowSnapshot> */
    private function slotRows(int $domainId, BlockSlot $slot): array
    {
        return array_values($slot->pageId !== null
            ? $this->blocks->listPageRows($domainId, $slot->pageId)
            : $this->blocks->listPositionRows($domainId, (string) $slot->position, $slot->menu));
    }

    /**
     * 행 자원 변경. before 는 되돌리기용 전체 상태(없던 행이면 null), after 는 존재 여부만 남긴다
     * (미리보기 화면은 자리 단위 after 로 그린다).
     *
     * @return array<string, mixed>
     */
    private function rowChange(int $domainId, int $rowId, ?BlockRowSnapshot $before): array
    {
        return [
            'resource_id' => 'block_row:' . $rowId,
            'resource_type' => 'block',
            'restore_phase' => 0,
            'row_id' => $rowId,
            'before' => $before !== null ? self::rowState($before) : null,
            'after' => ['exists' => $this->blocks->getRow($domainId, $rowId) !== null],
        ];
    }

    /**
     * 자리(정렬 범위) 자원 변경. before 는 행 ID 순서, after 는 미리보기에 쓸 최종 행 전체.
     *
     * @param list<int> $before
     * @return array<string, mixed>
     */
    private function slotChange(int $domainId, BlockSlot $slot, array $before): array
    {
        return [
            'resource_id' => $slot->resourceId(),
            'resource_type' => 'block_order',
            'restore_phase' => 10,
            'slot' => $slot->toArray(),
            'before' => ['row_ids' => $before],
            'after' => ['rows' => array_map([self::class, 'rowState'], $this->slotRows($domainId, $slot))],
        ];
    }

    /** @return array{row_id:int,revision:int,row:array<string,mixed>,columns:list<array<string,mixed>>} */
    public static function rowState(BlockRowSnapshot $row): array
    {
        return ['row_id' => $row->rowId, 'revision' => $row->revision, 'row' => $row->row, 'columns' => array_values($row->columns)];
    }

    /**
     * @param array<string, mixed> $result
     * @param list<array<string, mixed>> $changes
     */
    private function result(array $result, array $changes, array $warnings = []): SiteEditorOperationResult
    {
        return new SiteEditorOperationResult($result, $changes, array_values(array_unique($warnings)));
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function createdRowId(Result $result): int
    {
        $this->ensure($result);
        $rowId = (int) $result->get('row_id', 0);
        if ($rowId <= 0) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, '새 블록 행 ID 를 받지 못했습니다.');
        }
        return $rowId;
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function ensure(Result $result): void
    {
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage());
        }
    }

    private function invalid(string $message): \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, $message);
    }
}
