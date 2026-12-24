<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Block;

use Mublo\Contract\Block\BlockRowSnapshot;
use Mublo\Enum\Block\BlockPosition;
use Mublo\Service\Block\BlockRowService;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * 블록 행이 놓이는 자리(정렬 범위) — 페이지 하나, 또는 화면 위치(+메뉴 범위) 하나.
 *
 *     {"page_id": 12}
 *     {"position": "index"}            // 메인 화면 등 메뉴 범위가 없는 위치
 *     {"position": "left", "menu": "community"}
 *
 * index(메인 화면 본문)는 메뉴 범위가 없어 menu 를 주어도 버린다.
 *
 * resourceId() 는 BlockRowService 가 사이트 변경 기록에 쓰는 block_order 자원 ID 와 같아야 한다.
 */
final readonly class BlockSlot
{
    private function __construct(
        public ?int $pageId,
        public ?string $position,
        public ?string $menu
    ) {
    }

    /**
     * @param mixed $value
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public static function fromInput(mixed $value): self
    {
        if (!is_array($value) || array_diff(array_keys($value), ['page_id', 'position', 'menu']) !== []) {
            throw self::invalid();
        }
        $pageId = $value['page_id'] ?? null;
        $position = $value['position'] ?? null;
        $menu = $value['menu'] ?? null;
        if ($pageId !== null) {
            if (!is_int($pageId) || $pageId <= 0 || $position !== null || $menu !== null) {
                throw self::invalid();
            }
            return new self($pageId, null, null);
        }
        if (!is_string($position) || !in_array($position, BlockRowService::VALID_POSITIONS, true)) {
            throw self::invalid();
        }
        if ($menu !== null && (!is_string($menu) || $menu === '' || strlen($menu) > 100)) {
            throw self::invalid();
        }
        // index 는 그 자체가 메인 화면 본문이라 메뉴 범위가 없다 — 저장 경로(BlockRowService)도
        // position_menu 를 비운다. 여기서 맞추지 않으면 정렬 범위가 실제 행과 어긋난다.
        if ($position === BlockPosition::INDEX->value) {
            $menu = null;
        }
        return new self(null, $position, $menu);
    }

    public static function ofRow(BlockRowSnapshot $row): self
    {
        $pageId = $row->row['page_id'] ?? null;
        if ($pageId !== null && (int) $pageId > 0) {
            return new self((int) $pageId, null, null);
        }
        $menu = $row->row['position_menu'] ?? null;
        return new self(null, (string) ($row->row['position'] ?? ''), $menu !== null && $menu !== '' ? (string) $menu : null);
    }

    public function resourceId(): string
    {
        if ($this->pageId !== null) {
            return 'block_order:page:' . $this->pageId;
        }
        $id = 'block_order:screen:' . $this->position;
        return $this->menu !== null ? $id . ':menu:' . rawurlencode($this->menu) : $id;
    }

    public function equals(self $other): bool
    {
        return $this->resourceId() === $other->resourceId();
    }

    /** @return array{page_id?:int,position?:string,menu?:string} */
    public function toArray(): array
    {
        if ($this->pageId !== null) {
            return ['page_id' => $this->pageId];
        }
        return $this->menu !== null
            ? ['position' => (string) $this->position, 'menu' => $this->menu]
            : ['position' => (string) $this->position];
    }

    /** @return array{page_id:?int,position:?string,position_menu:?string} 행 저장 필드 */
    public function rowFields(): array
    {
        return ['page_id' => $this->pageId, 'position' => $this->position, 'position_menu' => $this->menu];
    }

    private static function invalid(): \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(
            SiteEditErrorCode::OPERATION_INVALID,
            'slot 은 {"page_id": 숫자} 또는 {"position": 위치, "menu": 메뉴코드(선택)} 이어야 합니다.'
        );
    }
}
