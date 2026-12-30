<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Menu;

use Mublo\Contract\Menu\MenuManagementInterface;
use Mublo\Contract\Menu\MenuPlacementDescriptor;
use Mublo\Contract\Menu\MenuTreeManagementInterface;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteProvisioningInterface;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Core\Result\Result;
use Mublo\Service\SiteEditor\ReferenceResolver;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * menu.* 도구 — 메인 메뉴 트리에 메뉴를 추가하고, 고치고, 옮기고, 트리에서 뺀다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | menu.add | {parent: 배치ID\|null} | {label, url?, target?, visibility?, min_level?, show_on_pc?, show_on_mobile?, is_active?, icon?, place?} |
 * | menu.update | {menu: 배치ID} | 고칠 필드(menu.add 와 같은 필드, place 제외) |
 * | menu.move | {menu: 배치ID} | {parent?: 배치ID\|null, place?} |
 * | menu.remove | {menu: 배치ID} | {} |
 *
 * place: {"before": 배치ID} | {"after": 배치ID} | {"index": 0부터} — 없으면 부모의 끝.
 *
 * - menu.remove 는 트리 배치와 그 하위 배치를 뺀다. 메뉴 항목 자체는 남는다(블록·짝 메뉴가 메뉴 코드를 참조하므로).
 * - 시스템 메뉴와 확장이 관리하는 메뉴(provider 가 core 가 아님)는 이름·표시 여부만 고칠 수 있고, 시스템 메뉴는 뺄 수 없다.
 *
 * 저장은 SiteProvisioningInterface·MenuManagementInterface·MenuTreeManagementInterface 로 한다.
 */
final class MenuOperationHandler implements SiteEditorOperationHandlerInterface
{
    public const TOOLS = ['menu.add', 'menu.update', 'menu.move', 'menu.remove'];

    /** 변경안이 바꿀 수 있는 메뉴 항목 필드. */
    public const FIELDS = ['label', 'url', 'target', 'visibility', 'min_level', 'show_on_pc', 'show_on_mobile', 'is_active', 'icon'];
    /** 되돌리기에 함께 남기는 푸터·유틸리티 표시 값 — 같은 묶음의 menu_list.update 가 같은 항목을 바꿀 수 있다. */
    private const LIST_FIELDS = ['show_in_footer', 'footer_order', 'show_in_utility', 'utility_order'];
    /** 시스템·확장 관리 메뉴에서 바꿀 수 있는 필드. */
    private const LOCKED_FIELDS = ['label', 'show_on_pc', 'show_on_mobile', 'is_active'];

    public function __construct(
        private readonly SiteProvisioningInterface $provisioning,
        private readonly MenuManagementInterface $menus,
        private readonly MenuTreeManagementInterface $tree
    ) {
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
        $tree = null;
        $loadTree = function () use (&$tree, $context): MenuTreeSnapshot {
            return $tree ??= MenuTreeSnapshot::read($this->tree, $context->domainId);
        };

        if ($tool === 'menu.add') {
            if (array_keys($target) !== ['parent']) {
                throw $this->invalid('menu.add 의 target 은 {parent} 입니다(루트는 null).');
            }
            if ($target['parent'] !== null && !ReferenceResolver::containsReference($target['parent'])) {
                $loadTree()->placement($target['parent']);
            }
            $values = $input;
            unset($values['place']);
            $this->assertValues($values, self::FIELDS);
            if (!is_string($values['label'] ?? null)) {
                throw $this->invalid('menu.add 에는 label 이 필요합니다.');
            }
        } else {
            if (array_keys($target) !== ['menu']) {
                throw $this->invalid("{$tool} 의 target 은 {menu} 입니다.");
            }
            $placement = ReferenceResolver::containsReference($target['menu']) ? null : $loadTree()->placement($target['menu']);
            if ($tool === 'menu.update') {
                if ($input === []) {
                    throw $this->invalid('menu.update 에는 고칠 필드가 필요합니다.');
                }
                $this->assertValues($input, $placement !== null && $this->isLocked($placement) ? self::LOCKED_FIELDS : self::FIELDS);
            } elseif ($tool === 'menu.move') {
                if (array_diff(array_keys($input), ['parent', 'place']) !== [] || $input === []) {
                    throw $this->invalid('menu.move 에는 parent 나 place 가 필요합니다.');
                }
                if (($input['parent'] ?? null) !== null && !ReferenceResolver::containsReference($input['parent'])) {
                    $loadTree()->placement($input['parent']);
                }
            } elseif ($input !== []) {
                throw $this->invalid('menu.remove 의 input 은 비어 있어야 합니다.');
            }
            if ($tool === 'menu.remove' && $placement !== null && $this->isSystem($placement)) {
                throw SiteEditRejection::of(SiteEditErrorCode::PERMISSION_DENIED, '시스템 메뉴는 트리에서 뺄 수 없습니다.', 'menu_placement:' . $placement->placementId);
            }
        }
        if (array_key_exists('place', $input) && !ReferenceResolver::containsReference($input['place'])) {
            $this->assertPlace($input['place']);
        }
        return $operation;
    }

    public function preview(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        // 엔진이 롤백되는 트랜잭션 안에서 부른다 — 적용과 같은 코드를 지난다.
        return $this->apply($operation, $context);
    }

    public function apply(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('menu.* operations must run inside a site mutation context.');
        }
        $operation = $this->validate($operation, $context);
        $domainId = $context->domainId;
        $tree = MenuTreeSnapshot::read($this->tree, $domainId);
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];

        return match ($operation['tool']) {
            'menu.add' => $this->add($domainId, $mutation, $tree, $target['parent'] === null ? null : $tree->placement($target['parent']), $input),
            'menu.update' => $this->update($domainId, $mutation, $tree, $tree->placement($target['menu']), $input),
            'menu.move' => $this->move($domainId, $mutation, $tree, $tree->placement($target['menu']), $input),
            'menu.remove' => $this->remove($domainId, $mutation, $tree, $tree->placement($target['menu'])),
            default => throw SiteEditRejection::of(SiteEditErrorCode::TOOL_NOT_SUPPORTED, '지원하지 않는 메뉴 도구입니다.'),
        };
    }

    /**
     * page.add 의 menu 입력 — {parent: 배치ID|null, place?} — 을 검증한다.
     *
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public function assertPageMenu(mixed $menu, SiteEditContext $context): void
    {
        if (!is_array($menu) || !array_key_exists('parent', $menu) || array_diff(array_keys($menu), ['parent', 'place']) !== []) {
            throw $this->invalid('page.add 의 menu 는 {parent: 배치ID|null, place?} 입니다.');
        }
        if ($menu['parent'] !== null && !ReferenceResolver::containsReference($menu['parent'])) {
            MenuTreeSnapshot::read($this->tree, $context->domainId)->placement($menu['parent']);
        }
        if (array_key_exists('place', $menu) && !ReferenceResolver::containsReference($menu['place'])) {
            $this->assertPlace($menu['place']);
        }
    }

    /**
     * 블록 페이지의 메뉴 항목을 만들어 트리에 놓는다 — menu.add 와 같은 저장·기록·되돌리기.
     *
     * 코어가 페이지를 만든 뒤 자동 등록하는 항목과 같은 모양(provider core/blockpage, url /p/코드)이라
     * 커밋 뒤 자동 등록이 이 항목을 찾아 따로 만들지 않는다.
     *
     * @param array{parent: int|null, place?: array<string, int>} $menu
     */
    public function addPageMenu(int $domainId, SiteMutationContext $mutation, array $menu, string $label, string $url): SiteEditorOperationResult
    {
        $tree = MenuTreeSnapshot::read($this->tree, $domainId);
        $input = ['label' => $label, 'url' => $url];
        if (array_key_exists('place', $menu)) {
            $input['place'] = $menu['place'];
        }
        return $this->add(
            $domainId,
            $mutation,
            $tree,
            $menu['parent'] === null ? null : $tree->placement($menu['parent']),
            $input,
            ['provider_type' => 'core', 'provider_name' => 'blockpage']
        );
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $provider
     */
    private function add(int $domainId, SiteMutationContext $mutation, MenuTreeSnapshot $before, ?MenuPlacementDescriptor $parent, array $input, array $provider = ['provider_type' => 'core']): SiteEditorOperationResult
    {
        $parentCode = $parent?->pathCode;
        $values = array_intersect_key($input, array_flip(self::FIELDS));
        $created = $this->ensure($this->provisioning->createMenuItem($domainId, $values + $provider, $mutation));
        $menuCode = (string) $created->get('menu_code');
        $itemId = (int) $created->get('item_id');
        $placed = $this->ensure($this->provisioning->placeMenuItem($domainId, $menuCode, $parentCode, $mutation));
        $placementId = (int) $placed->get('node_id');
        $this->position($domainId, $mutation, $placementId, $parent, $input['place'] ?? null);

        return $this->result(
            ['item_id' => $itemId, 'menu_code' => $menuCode, 'placement_id' => $placementId],
            [
                self::itemChange($menuCode, $itemId, null),
                $this->childrenChange($before, $parentCode),
            ],
            $domainId
        );
    }

    /** @param array<string, mixed> $input */
    private function update(int $domainId, SiteMutationContext $mutation, MenuTreeSnapshot $before, MenuPlacementDescriptor $menu, array $input): SiteEditorOperationResult
    {
        if ($menu->itemId === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::TARGET_NOT_FOUND, '이 메뉴 배치에는 고칠 메뉴 항목이 없습니다.', 'menu_placement:' . $menu->placementId);
        }
        $this->assertValues($input, $this->isLocked($menu) ? self::LOCKED_FIELDS : self::FIELDS);
        $this->ensure($this->menus->updateMenu($domainId, $menu->itemId, $input, $mutation));
        return $this->result(
            ['item_id' => $menu->itemId, 'menu_code' => $menu->menuCode, 'placement_id' => $menu->placementId],
            [self::itemChange($menu->menuCode, $menu->itemId, self::restorable($menu->label, $menu->url, $menu->itemValues))],
            $domainId
        );
    }

    /** @param array<string, mixed> $input */
    private function move(int $domainId, SiteMutationContext $mutation, MenuTreeSnapshot $before, MenuPlacementDescriptor $menu, array $input): SiteEditorOperationResult
    {
        $from = $menu->parentCode;
        $parent = array_key_exists('parent', $input)
            ? ($input['parent'] === null ? null : $before->placement($input['parent']))
            : $before->findByPath($from);
        $to = $parent?->pathCode;
        if ($to !== $from) {
            $siblings = array_values(array_filter($before->children($to), static fn (MenuPlacementDescriptor $p): bool => $p->placementId !== $menu->placementId));
            $last = $siblings === [] ? null : end($siblings)->placementId;
            $this->ensure($this->tree->movePlacement($domainId, $menu->placementId, $parent?->placementId, $last, $mutation));
        }
        $this->position($domainId, $mutation, $menu->placementId, $parent, $input['place'] ?? null);

        $changes = [$this->childrenChange($before, $from)];
        if ($to !== $from) {
            $changes[] = $this->childrenChange($before, $to);
        }
        return $this->result(['placement_id' => $menu->placementId, 'menu_code' => $menu->menuCode], $changes, $domainId);
    }

    private function remove(int $domainId, SiteMutationContext $mutation, MenuTreeSnapshot $before, MenuPlacementDescriptor $menu): SiteEditorOperationResult
    {
        if ($this->isSystem($menu)) {
            throw SiteEditRejection::of(SiteEditErrorCode::PERMISSION_DENIED, '시스템 메뉴는 트리에서 뺄 수 없습니다.', 'menu_placement:' . $menu->placementId);
        }
        $this->ensure($this->tree->removePlacement($domainId, $menu->placementId, $mutation));
        return $this->result(
            ['placement_id' => $menu->placementId, 'menu_code' => $menu->menuCode],
            [$this->childrenChange($before, $menu->parentCode)],
            $domainId
        );
    }

    /**
     * 부모 안에서 원하는 자리로 옮긴다. 배치 ID 는 바뀌지 않는다.
     */
    private function position(int $domainId, SiteMutationContext $mutation, int $placementId, ?MenuPlacementDescriptor $parent, mixed $place): void
    {
        if ($place === null) {
            return;
        }
        $this->assertPlace($place);
        $tree = MenuTreeSnapshot::read($this->tree, $domainId);
        $current = $tree->placement($placementId);
        $siblings = array_values(array_filter(
            $tree->children($current->parentCode),
            static fn (MenuPlacementDescriptor $p): bool => $p->placementId !== $placementId
        ));
        $ids = array_map(static fn (MenuPlacementDescriptor $p): int => $p->placementId, $siblings);
        if (array_key_exists('index', $place)) {
            $at = max(0, min((int) $place['index'], count($ids)));
        } else {
            $anchor = (int) ($place['before'] ?? $place['after']);
            $found = array_search($anchor, $ids, true);
            if ($found === false) {
                throw SiteEditRejection::of(SiteEditErrorCode::TARGET_NOT_FOUND, "기준 메뉴 배치 {$anchor} 가 같은 부모 아래에 없습니다.", 'menu_placement:' . $anchor);
            }
            $at = array_key_exists('before', $place) ? $found : $found + 1;
        }
        $after = $at === 0 ? null : $ids[$at - 1];
        $this->ensure($this->tree->movePlacement($domainId, $placementId, $parent?->placementId, $after, $mutation));
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $allowed
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public function assertValues(array $values, array $allowed): void
    {
        $unknown = array_diff(array_keys($values), $allowed);
        if ($unknown !== []) {
            throw SiteEditRejection::of(
                in_array($unknown[array_key_first($unknown)], self::FIELDS, true) ? SiteEditErrorCode::PERMISSION_DENIED : SiteEditErrorCode::OPERATION_INVALID,
                '이 메뉴에서 바꿀 수 없는 필드입니다: ' . implode(', ', $unknown)
            );
        }
        foreach ($values as $field => $value) {
            $valid = match ($field) {
                'label' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 100,
                'url' => $value === null || (is_string($value) && strlen($value) <= 500
                    && preg_match('~^(/|#|https?://)~i', $value) === 1),
                'target' => in_array($value, ['_self', '_blank'], true),
                'visibility' => in_array($value, ['all', 'guest', 'member'], true),
                'min_level' => is_int($value) && $value >= 0 && $value <= 255,
                'show_on_pc', 'show_on_mobile', 'is_active' => is_bool($value),
                'icon' => $value === null || (is_string($value) && preg_match('/^[a-z0-9 _-]{0,100}$/i', $value) === 1),
                default => false,
            };
            if (!$valid) {
                throw $this->invalid("메뉴 필드 {$field} 값이 올바르지 않습니다.");
            }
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
            throw $this->invalid('place 는 {"before": 배치ID}, {"after": 배치ID}, {"index": 0부터} 중 하나입니다.');
        }
    }

    private function isLocked(MenuPlacementDescriptor $menu): bool
    {
        return $this->isSystem($menu) || (string) ($menu->itemValues['provider_type'] ?? 'core') !== 'core';
    }

    private function isSystem(MenuPlacementDescriptor $menu): bool
    {
        return (int) ($menu->itemValues['is_system'] ?? 0) === 1;
    }

    /**
     * 메뉴 항목을 되돌릴 때 다시 쓸 값.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function restorable(string $label, ?string $url, array $values): array
    {
        return array_intersect_key($values + ['label' => $label, 'url' => $url], array_flip([...self::FIELDS, ...self::LIST_FIELDS]));
    }

    /**
     * @param array<string, mixed>|null $before 없던 메뉴면 null
     * @return array<string, mixed>
     */
    public static function itemChange(string $menuCode, int $itemId, ?array $before): array
    {
        return [
            'resource_id' => MenuTreeSnapshot::itemResourceId($menuCode),
            'resource_type' => 'menu',
            'restore_phase' => 0,
            'menu_code' => $menuCode,
            'item_id' => $itemId,
            'before' => $before,
        ];
    }

    /** @return array<string, mixed> */
    private function childrenChange(MenuTreeSnapshot $before, ?string $parentCode): array
    {
        return [
            'resource_id' => MenuTreeSnapshot::childrenResourceId($parentCode),
            'resource_type' => 'menu_children',
            // 위 단계부터 되돌린다 — 부모 아래 하위 구조를 다시 세운 뒤 그 아래를 고친다.
            'restore_phase' => 10 + MenuTreeSnapshot::depthOf($parentCode),
            'parent_code' => $parentCode,
            'before' => ['children' => $before->subtree($parentCode)],
        ];
    }

    /**
     * @param array<string, mixed> $result
     * @param list<array<string, mixed>> $changes
     */
    private function result(array $result, array $changes, int $domainId): SiteEditorOperationResult
    {
        // 미리보기 화면용 최종 트리. 되돌리기 대상이 아니다.
        $changes[] = [
            'resource_id' => 'menu_tree',
            'resource_type' => 'menu_tree',
            'restore_phase' => 0,
            'before' => ['preview_only' => true],
            'after' => ['placements' => MenuTreeSnapshot::read($this->tree, $domainId)->toPreview()],
        ];
        return new SiteEditorOperationResult($result, $changes);
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function ensure(Result $result): Result
    {
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage());
        }
        return $result;
    }

    private function invalid(string $message): \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, $message);
    }
}
