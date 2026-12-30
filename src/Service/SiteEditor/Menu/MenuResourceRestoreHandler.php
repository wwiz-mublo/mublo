<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Menu;

use Mublo\Contract\Menu\MenuManagementInterface;
use Mublo\Contract\Menu\MenuPlacementDescriptor;
use Mublo\Contract\Menu\MenuTreeManagementInterface;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteProvisioningInterface;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Core\Result\Result;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * menu·menu_children 자원을 변경 묶음 적용 전으로 되돌린다.
 *
 * - menu(단계 0): 이 묶음이 만든 메뉴는 지우고, 고친 메뉴는 이전 값으로 돌린다.
 * - menu_children(단계 10+깊이): 부모 아래 자식 구성을 이전과 같게 맞춘다. 이전에 없던 자식은 빼고,
 *   빠진 자식은 하위 구조째 다시 놓고, 순서를 맞춘다. 얕은 부모부터 되돌리므로 다시 놓은 하위 구조의
 *   세부는 더 깊은 부모의 되돌리기가 마저 맞춘다. 다시 놓은 배치는 새 배치 ID 를 받는다.
 * - menu_tree·menu_list: 미리보기 화면용 기록이라 되돌릴 것이 없다.
 */
final class MenuResourceRestoreHandler implements SiteEditorResourceRestoreHandlerInterface
{
    public function __construct(
        private readonly SiteProvisioningInterface $provisioning,
        private readonly MenuManagementInterface $menus,
        private readonly MenuTreeManagementInterface $tree
    ) {
    }

    public function supportsResource(string $resourceType): bool
    {
        return in_array($resourceType, ['menu', 'menu_children', 'menu_tree', 'menu_list'], true);
    }

    public function validateRestore(array $snapshot, SiteEditContext $context): array
    {
        $valid = match ($snapshot['resource_type'] ?? null) {
            'menu' => is_int($snapshot['item_id'] ?? null) && array_key_exists('before', $snapshot)
                && ($snapshot['before'] === null || is_array($snapshot['before'])),
            'menu_children' => array_key_exists('parent_code', $snapshot)
                && ($snapshot['parent_code'] === null || is_string($snapshot['parent_code']))
                && is_array($snapshot['before']['children'] ?? null),
            'menu_tree', 'menu_list' => true,
            default => false,
        };
        if (!$valid) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, '되돌리기 기록이 손상되었습니다.', (string) ($snapshot['resource_id'] ?? ''));
        }
        return $snapshot;
    }

    public function restore(array $snapshot, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Menu restore must run inside a site mutation context.');
        }
        if (in_array($snapshot['resource_type'], ['menu_tree', 'menu_list'], true) || ($snapshot['after_fingerprint'] ?? null) === null) {
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        $domainId = $context->domainId;
        $resourceId = (string) $snapshot['resource_id'];

        if ($snapshot['resource_type'] === 'menu') {
            $itemId = (int) $snapshot['item_id'];
            $this->ensure(
                $snapshot['before'] === null
                    ? $this->menus->removeMenu($domainId, $itemId, $mutation)
                    : $this->menus->updateMenu($domainId, $itemId, $snapshot['before'], $mutation),
                $resourceId
            );
            return new SiteEditorOperationResult(['restored' => true]);
        }

        $parentCode = $snapshot['parent_code'];
        $tree = MenuTreeSnapshot::read($this->tree, $domainId);
        if ($parentCode !== null && $tree->findByPath($parentCode) === null) {
            // 부모 배치가 없다 — 더 얕은 부모의 되돌리기가 하위 구조째 다시 놓지 않은 자리다.
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        /** @var list<array{menu_code:string,children:list<mixed>}> $desired */
        $desired = $snapshot['before']['children'];
        $desiredCodes = array_map(static fn (array $child): string => (string) $child['menu_code'], $desired);

        foreach ($tree->children($parentCode) as $child) {
            if (!in_array($child->menuCode, $desiredCodes, true)) {
                $this->ensure($this->tree->removePlacement($domainId, $child->placementId, $mutation), $resourceId);
            }
        }
        $present = array_map(
            static fn (MenuPlacementDescriptor $child): string => $child->menuCode,
            MenuTreeSnapshot::read($this->tree, $domainId)->children($parentCode)
        );
        foreach ($desired as $child) {
            if (!in_array((string) $child['menu_code'], $present, true)) {
                $this->placeSubtree($domainId, $mutation, (string) $child['menu_code'], $parentCode, (array) $child['children'], $resourceId);
            }
        }

        $tree = MenuTreeSnapshot::read($this->tree, $domainId);
        $children = $tree->children($parentCode);
        $current = array_map(static fn (MenuPlacementDescriptor $c): int => $c->placementId, $children);
        $byCode = [];
        foreach ($children as $child) {
            $byCode[$child->menuCode] = $child->placementId;
        }
        $ordered = [];
        foreach ($desiredCodes as $code) {
            if (isset($byCode[$code])) {
                $ordered[] = $byCode[$code];
            }
        }
        foreach ($current as $id) {
            if (!in_array($id, $ordered, true)) {
                $ordered[] = $id;
            }
        }
        if ($ordered !== $current && $ordered !== []) {
            $this->ensure(
                $this->tree->reorderChildren($domainId, $tree->findByPath($parentCode)?->placementId, $ordered, $mutation),
                $resourceId
            );
        }
        return new SiteEditorOperationResult(['restored' => true]);
    }

    /** @param list<mixed> $children */
    private function placeSubtree(int $domainId, SiteMutationContext $mutation, string $menuCode, ?string $parentCode, array $children, string $resourceId): void
    {
        $placed = $this->provisioning->placeMenuItem($domainId, $menuCode, $parentCode, $mutation);
        $this->ensure($placed, $resourceId);
        $path = (string) $placed->get('path_code', $parentCode === null ? $menuCode : $parentCode . '>' . $menuCode);
        foreach ($children as $child) {
            if (is_array($child) && is_string($child['menu_code'] ?? null)) {
                $this->placeSubtree($domainId, $mutation, $child['menu_code'], $path, (array) ($child['children'] ?? []), $resourceId);
            }
        }
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function ensure(Result $result, string $resourceId): void
    {
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage(), $resourceId);
        }
    }
}
