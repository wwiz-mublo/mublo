<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Menu;

use Mublo\Contract\Menu\MenuPlacementDescriptor;
use Mublo\Contract\Menu\MenuTreeManagementInterface;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * 한 시점의 메뉴 트리(배치 목록)를 읽기 쉽게 감싼다.
 *
 * 배치(placement)는 menu_tree 한 행이다. 같은 메뉴가 여러 곳에 놓일 수 있으므로 대상은 배치 ID 로 정한다.
 * 부모는 path_code 로 가리킨다(루트는 null). resource ID 는 MenuService 의 사이트 변경 기록과 같은 규칙을 쓴다.
 */
final class MenuTreeSnapshot
{
    /** @var array<int, MenuPlacementDescriptor> */
    private array $byId = [];

    /** @param list<MenuPlacementDescriptor> $placements */
    private function __construct(array $placements)
    {
        foreach ($placements as $placement) {
            $this->byId[$placement->placementId] = $placement;
        }
    }

    public static function read(MenuTreeManagementInterface $tree, int $domainId): self
    {
        return new self($tree->listPlacements($domainId));
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    public function placement(mixed $placementId): MenuPlacementDescriptor
    {
        if (!is_int($placementId) || $placementId <= 0) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, 'menu 는 메뉴 배치 ID(양의 정수)나 앞선 결과 참조여야 합니다.');
        }
        $placement = $this->byId[$placementId] ?? null;
        if ($placement === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::TARGET_NOT_FOUND, "메뉴 배치 {$placementId} 를 찾을 수 없습니다.", 'menu_placement:' . $placementId);
        }
        return $placement;
    }

    public function findByPath(?string $pathCode): ?MenuPlacementDescriptor
    {
        if ($pathCode === null) {
            return null;
        }
        foreach ($this->byId as $placement) {
            if ($placement->pathCode === $pathCode) {
                return $placement;
            }
        }
        return null;
    }

    /** @return list<MenuPlacementDescriptor> 부모의 직계 자식, 정렬 순서대로 */
    public function children(?string $parentCode): array
    {
        $children = array_values(array_filter(
            $this->byId,
            static fn (MenuPlacementDescriptor $p): bool => $p->parentCode === $parentCode
        ));
        usort($children, static fn (MenuPlacementDescriptor $a, MenuPlacementDescriptor $b): int =>
            [$a->sortOrder, $a->placementId] <=> [$b->sortOrder, $b->placementId]);
        return $children;
    }

    /**
     * 되돌리기용 하위 구조 — 부모 아래 자식과 그 아래 전체를 메뉴 코드로 적는다.
     *
     * @return list<array{menu_code:string,children:list<mixed>}>
     */
    public function subtree(?string $parentCode): array
    {
        return array_map(
            fn (MenuPlacementDescriptor $child): array => [
                'menu_code' => $child->menuCode,
                'children' => $this->subtree($child->pathCode),
            ],
            $this->children($parentCode)
        );
    }

    /** @return list<array<string, mixed>> 미리보기용 전체 트리 */
    public function toPreview(): array
    {
        $rows = [];
        foreach ($this->byId as $placement) {
            $rows[] = [
                'placement_id' => $placement->placementId,
                'menu_code' => $placement->menuCode,
                'path_code' => $placement->pathCode,
                'parent_code' => $placement->parentCode,
                'depth' => $placement->depth,
                'sort_order' => $placement->sortOrder,
                'label' => $placement->label,
                'url' => $placement->url,
                'item_id' => $placement->itemId,
                'item' => $placement->itemValues,
            ];
        }
        usort($rows, static fn (array $a, array $b): int =>
            [$a['depth'], (string) $a['parent_code'], $a['sort_order'], $a['placement_id']]
            <=> [$b['depth'], (string) $b['parent_code'], $b['sort_order'], $b['placement_id']]);
        return $rows;
    }

    /** MenuService::menuChildrenResourceId() 와 같은 규칙. */
    public static function childrenResourceId(?string $parentCode): string
    {
        if ($parentCode === null) {
            return 'menu_children:root';
        }
        $readable = 'menu_children:' . $parentCode;
        return strlen($readable) <= 191 ? $readable : 'menu_children:sha256:' . hash('sha256', $parentCode);
    }

    public static function itemResourceId(string $menuCode): string
    {
        return 'menu:' . rawurlencode($menuCode);
    }

    public static function depthOf(?string $parentCode): int
    {
        return $parentCode === null ? 0 : substr_count($parentCode, '>') + 1;
    }
}
