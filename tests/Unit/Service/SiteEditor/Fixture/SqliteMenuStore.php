<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Fixture;

use Mublo\Contract\Menu\MenuItemDescriptor;
use Mublo\Contract\Menu\MenuItemQueryInterface;
use Mublo\Contract\Menu\MenuManagementInterface;
use Mublo\Contract\Menu\MenuPlacementDescriptor;
use Mublo\Contract\Menu\MenuTreeManagementInterface;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationFingerprint;
use Mublo\Contract\Site\SiteProvisioningInterface;
use Mublo\Core\Result\Result;
use Mublo\Infrastructure\Database\Database;

/**
 * 메뉴 저장 계약의 SQLite 구현 — MenuService 의 관찰 가능한 규칙만 흉내 낸다.
 *
 * - 배치 이동은 배치 ID 를 유지하고 하위 path 를 함께 바꾼다
 * - 배치 제거는 하위 배치까지 지운다. 메뉴 항목 삭제는 그 메뉴의 모든 배치를 지운다
 * - 바뀐 메뉴(menu:코드)와 부모별 자식 구성(menu_children:부모)을 변경 문맥에 기록한다
 */
final class SqliteMenuStore implements SiteProvisioningInterface, MenuManagementInterface, MenuItemQueryInterface, MenuTreeManagementInterface
{
    private const FIELDS = ['label', 'url', 'target', 'visibility', 'min_level', 'show_on_pc', 'show_on_mobile', 'is_active', 'icon', 'is_system', 'provider_type', 'provider_name', 'pair_code', 'show_in_footer', 'footer_order', 'show_in_utility', 'utility_order'];

    private int $codeSeq = 0;

    public function __construct(private readonly Database $db)
    {
        $db->execute('CREATE TABLE test_menu_items (item_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, menu_code TEXT NOT NULL, values_json TEXT NOT NULL)');
        $db->execute('CREATE TABLE test_menu_tree (node_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, menu_code TEXT NOT NULL, path_code TEXT NOT NULL, parent_code TEXT NULL, depth INTEGER NOT NULL, sort_order INTEGER NOT NULL)');
    }

    /** 테스트 준비 — 기록 없이 메뉴를 만들고 놓는다. @param array<string,mixed> $values @return array{item_id:int,menu_code:string,node_id:int} */
    public function seed(int $domainId, string $label, ?string $parentCode = null, array $values = []): array
    {
        $created = $this->createMenuItem($domainId, ['label' => $label] + $values);
        $placed = $this->placeMenuItem($domainId, (string) $created->get('menu_code'), $parentCode);
        return ['item_id' => (int) $created->get('item_id'), 'menu_code' => (string) $created->get('menu_code'), 'node_id' => (int) $placed->get('node_id'), 'path_code' => (string) $placed->get('path_code')];
    }

    public function createMenuItem(int $domainId, array $data, ?SiteMutationContext $mutationContext = null): Result
    {
        if (empty($data['label'])) {
            return Result::failure('메뉴명은 필수입니다.');
        }
        $code = 'm' . str_pad((string) ++$this->codeSeq, 3, '0', STR_PAD_LEFT);
        $values = $this->normalize(array_intersect_key($data, array_flip(self::FIELDS))) + [
            'url' => null, 'target' => '_self', 'visibility' => 'all', 'min_level' => 0, 'show_on_pc' => 1,
            'show_on_mobile' => 1, 'is_active' => 1, 'icon' => null, 'is_system' => 0, 'provider_type' => 'core',
            'pair_code' => null, 'show_in_footer' => 0, 'footer_order' => 0, 'show_in_utility' => 0, 'utility_order' => 0,
        ];
        $this->db->execute('INSERT INTO test_menu_items (domain_id, menu_code, values_json) VALUES (?, ?, ?)', [$domainId, $code, json_encode($values)]);
        $itemId = (int) $this->db->getPdo()->lastInsertId();
        $this->recordItem($domainId, $code, $mutationContext);
        return Result::success('', ['item_id' => $itemId, 'menu_code' => $code]);
    }

    public function placeMenuItem(int $domainId, string $menuCode, ?string $parentCode = null, ?SiteMutationContext $mutationContext = null): Result
    {
        if ($this->item($domainId, $menuCode) === null) {
            return Result::failure('메뉴 아이템을 찾을 수 없습니다.');
        }
        $depth = 1;
        $path = $menuCode;
        if ($parentCode !== null) {
            $parent = $this->db->selectOne('SELECT * FROM test_menu_tree WHERE domain_id = ? AND path_code = ?', [$domainId, $parentCode]);
            if ($parent === null) {
                return Result::failure('부모 메뉴를 찾을 수 없습니다.');
            }
            $depth = (int) $parent['depth'] + 1;
            $path = $parentCode . '>' . $menuCode;
        }
        $order = count($this->childRows($domainId, $parentCode)) + 1;
        $this->db->execute(
            'INSERT INTO test_menu_tree (domain_id, menu_code, path_code, parent_code, depth, sort_order) VALUES (?, ?, ?, ?, ?, ?)',
            [$domainId, $menuCode, $path, $parentCode, $depth, $order]
        );
        $nodeId = (int) $this->db->getPdo()->lastInsertId();
        $this->recordChildren($domainId, [$parentCode], $mutationContext);
        return Result::success('', ['node_id' => $nodeId, 'path_code' => $path]);
    }

    public function updateMenu(int $domainId, int $itemId, array $values, ?SiteMutationContext $mutationContext = null): Result
    {
        $row = $this->db->selectOne('SELECT * FROM test_menu_items WHERE item_id = ? AND domain_id = ?', [$itemId, $domainId]);
        if ($row === null) {
            return Result::failure('메뉴를 찾을 수 없습니다.');
        }
        $merged = array_replace(json_decode((string) $row['values_json'], true), $this->normalize(array_intersect_key($values, array_flip(self::FIELDS))));
        $this->db->execute('UPDATE test_menu_items SET values_json = ? WHERE item_id = ?', [json_encode($merged), $itemId]);
        $this->recordItem($domainId, (string) $row['menu_code'], $mutationContext);
        return Result::success();
    }

    public function removeMenu(int $domainId, int $itemId, ?SiteMutationContext $mutationContext = null): Result
    {
        $row = $this->db->selectOne('SELECT * FROM test_menu_items WHERE item_id = ? AND domain_id = ?', [$itemId, $domainId]);
        if ($row === null) {
            return Result::failure('메뉴를 찾을 수 없습니다.');
        }
        $code = (string) $row['menu_code'];
        $parents = array_map(static fn (array $n): ?string => $n['parent_code'], $this->db->select('SELECT parent_code FROM test_menu_tree WHERE domain_id = ? AND menu_code = ?', [$domainId, $code]));
        $this->db->execute('DELETE FROM test_menu_tree WHERE domain_id = ? AND menu_code = ?', [$domainId, $code]);
        $this->db->execute('DELETE FROM test_menu_items WHERE item_id = ?', [$itemId]);
        $mutationContext?->changed('menu:' . rawurlencode($code), 'menu', SiteMutationFingerprint::hash(['deleted' => true, 'menu_code' => $code]));
        $this->recordChildren($domainId, $parents, $mutationContext);
        return Result::success();
    }

    public function listPlacements(int $domainId): array
    {
        $rows = $this->db->select('SELECT t.*, i.item_id, i.values_json FROM test_menu_tree t JOIN test_menu_items i ON i.menu_code = t.menu_code AND i.domain_id = t.domain_id WHERE t.domain_id = ? ORDER BY t.depth, t.sort_order', [$domainId]);
        return array_map(static function (array $row): MenuPlacementDescriptor {
            $values = json_decode((string) $row['values_json'], true);
            return new MenuPlacementDescriptor(
                (int) $row['node_id'], (string) $row['menu_code'], (string) $row['path_code'],
                $row['parent_code'] !== null ? (string) $row['parent_code'] : null,
                (int) $row['depth'], (int) $row['sort_order'], (string) $values['label'],
                $values['url'] ?? null, (int) $row['item_id'], $values
            );
        }, $rows);
    }

    public function movePlacement(int $domainId, int $placementId, ?int $newParentPlacementId, ?int $afterPlacementId = null, ?SiteMutationContext $mutationContext = null): Result
    {
        $node = $this->node($domainId, $placementId);
        $parent = $newParentPlacementId !== null ? $this->node($domainId, $newParentPlacementId) : null;
        if ($node === null || ($newParentPlacementId !== null && $parent === null)) {
            return Result::failure('메뉴 배치를 찾을 수 없습니다.');
        }
        $oldPath = (string) $node['path_code'];
        $newParentCode = $parent !== null ? (string) $parent['path_code'] : null;
        if ($newParentCode !== null && ($newParentCode === $oldPath || str_starts_with($newParentCode, $oldPath . '>'))) {
            return Result::failure('메뉴를 자기 하위로 옮길 수 없습니다.');
        }
        $oldParentCode = $node['parent_code'];
        $newPath = ($newParentCode !== null ? $newParentCode . '>' : '') . $node['menu_code'];
        $depthDelta = ($parent !== null ? (int) $parent['depth'] + 1 : 1) - (int) $node['depth'];
        $subtree = $this->db->select('SELECT * FROM test_menu_tree WHERE domain_id = ? AND (path_code = ? OR path_code LIKE ?)', [$domainId, $oldPath, $oldPath . '>%']);
        foreach ($subtree as $row) {
            $path = $newPath . substr((string) $row['path_code'], strlen($oldPath));
            $parentCode = (int) $row['node_id'] === $placementId ? $newParentCode : $newPath . substr((string) $row['parent_code'], strlen($oldPath));
            $this->db->execute('UPDATE test_menu_tree SET path_code = ?, parent_code = ?, depth = depth + ? WHERE node_id = ?', [$path, $parentCode, $depthDelta, (int) $row['node_id']]);
        }
        $siblings = array_values(array_filter(
            array_map(static fn (array $r): int => (int) $r['node_id'], $this->childRows($domainId, $newParentCode)),
            static fn (int $id): bool => $id !== $placementId
        ));
        $at = $afterPlacementId === null ? 0 : array_search($afterPlacementId, $siblings, true);
        if ($at === false) {
            return Result::failure('기준 메뉴가 새 부모의 직계 자식이 아닙니다.');
        }
        array_splice($siblings, $afterPlacementId === null ? 0 : $at + 1, 0, [$placementId]);
        $this->writeOrder($siblings);
        if ($oldParentCode !== $newParentCode) {
            $this->writeOrder(array_map(static fn (array $r): int => (int) $r['node_id'], $this->childRows($domainId, $oldParentCode)));
        }
        $this->recordChildren($domainId, [$oldParentCode, $newParentCode], $mutationContext);
        return Result::success('', ['node_id' => $placementId, 'path_code' => $newPath]);
    }

    public function reorderChildren(int $domainId, ?int $parentPlacementId, array $orderedPlacementIds, ?SiteMutationContext $mutationContext = null): Result
    {
        $parentCode = $parentPlacementId !== null ? ($this->node($domainId, $parentPlacementId)['path_code'] ?? null) : null;
        $current = array_map(static fn (array $r): int => (int) $r['node_id'], $this->childRows($domainId, $parentCode));
        $a = $current;
        $b = array_map('intval', $orderedPlacementIds);
        sort($a);
        sort($b);
        if ($a !== $b) {
            return Result::failure('같은 부모의 모든 직계 메뉴를 중복 없이 지정해야 합니다.');
        }
        $this->writeOrder(array_map('intval', $orderedPlacementIds));
        $this->recordChildren($domainId, [$parentCode], $mutationContext);
        return Result::success();
    }

    public function removePlacement(int $domainId, int $placementId, ?SiteMutationContext $mutationContext = null): Result
    {
        $node = $this->node($domainId, $placementId);
        if ($node === null) {
            return Result::failure('메뉴 배치를 찾을 수 없습니다.');
        }
        $path = (string) $node['path_code'];
        $this->db->execute('DELETE FROM test_menu_tree WHERE domain_id = ? AND (path_code = ? OR path_code LIKE ?)', [$domainId, $path, $path . '>%']);
        $this->recordChildren($domainId, [$node['parent_code']], $mutationContext);
        return Result::success();
    }

    public function listItems(int $domainId): array
    {
        return array_map(static function (array $row): MenuItemDescriptor {
            $values = json_decode((string) $row['values_json'], true);
            return new MenuItemDescriptor((int) $row['item_id'], (string) $row['menu_code'], (string) $values['label'], $values['url'] ?? null, $values);
        }, $this->db->select('SELECT * FROM test_menu_items WHERE domain_id = ? ORDER BY item_id', [$domainId]));
    }

    public function findProviderMenus(int $domainId, string $providerType, string $providerName): array
    {
        return [];
    }

    public function findMenusByUrlPrefix(int $domainId, string $urlPrefix): array
    {
        return [];
    }

    public function ensureMenuItem(int $domainId, string $provisioningKey, array $data, ?SiteMutationContext $mutationContext = null): Result
    {
        throw new \LogicException('not used');
    }

    public function ensureMenuPlacement(int $domainId, string $menuCode, ?string $parentCode = null, ?SiteMutationContext $mutationContext = null): Result
    {
        throw new \LogicException('not used');
    }

    public function ensurePageMenuPlacement(int $domainId, string $pageCode, ?string $parentCode = null, ?SiteMutationContext $mutationContext = null): Result
    {
        throw new \LogicException('not used');
    }

    public function setPackageFrameOverride(int $domainId, string $package, ?string $skin, ?SiteMutationContext $mutationContext = null): Result
    {
        throw new \LogicException('not used');
    }

    public function updateCompanyConfig(int $domainId, array $values, ?SiteMutationContext $mutationContext = null): Result
    {
        throw new \LogicException('not used');
    }

    public function updateSiteConfig(int $domainId, array $values, ?SiteMutationContext $mutationContext = null): Result
    {
        throw new \LogicException('not used');
    }

    public function updateThemeConfig(int $domainId, array $values, ?SiteMutationContext $mutationContext = null): Result
    {
        throw new \LogicException('not used');
    }

    public function updateSeoConfig(int $domainId, array $values, ?SiteMutationContext $mutationContext = null): Result
    {
        throw new \LogicException('not used');
    }

    public function applyScreen(int $domainId, array $kit, string $mode = self::MODE_REPLACE, ?SiteMutationContext $mutationContext = null): Result
    {
        throw new \LogicException('not used');
    }

    /** @return list<string> 루트부터 깊이 순서로 "부모경로/라벨" */
    public function outline(int $domainId): array
    {
        $lines = [];
        $walk = function (?string $parent, string $indent) use (&$walk, &$lines, $domainId): void {
            foreach ($this->childRows($domainId, $parent) as $row) {
                $values = json_decode((string) $this->item($domainId, (string) $row['menu_code'])['values_json'], true);
                $lines[] = $indent . $values['label'] . ((int) $values['is_active'] === 1 ? '' : ' (off)');
                $walk((string) $row['path_code'], $indent . '  ');
            }
        };
        $walk(null, '');
        return $lines;
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    private function normalize(array $values): array
    {
        foreach (['show_on_pc', 'show_on_mobile', 'is_active', 'is_system', 'min_level', 'show_in_footer', 'footer_order', 'show_in_utility', 'utility_order'] as $field) {
            if (array_key_exists($field, $values)) {
                $values[$field] = (int) $values[$field];
            }
        }
        return $values;
    }

    /** @return array<string,mixed>|null */
    private function item(int $domainId, string $code): ?array
    {
        return $this->db->selectOne('SELECT * FROM test_menu_items WHERE domain_id = ? AND menu_code = ?', [$domainId, $code]);
    }

    /** @return array<string,mixed>|null */
    private function node(int $domainId, int $nodeId): ?array
    {
        return $this->db->selectOne('SELECT * FROM test_menu_tree WHERE domain_id = ? AND node_id = ?', [$domainId, $nodeId]);
    }

    /** @return list<array<string,mixed>> */
    private function childRows(int $domainId, ?string $parentCode): array
    {
        return $parentCode === null
            ? $this->db->select('SELECT * FROM test_menu_tree WHERE domain_id = ? AND parent_code IS NULL ORDER BY sort_order, node_id', [$domainId])
            : $this->db->select('SELECT * FROM test_menu_tree WHERE domain_id = ? AND parent_code = ? ORDER BY sort_order, node_id', [$domainId, $parentCode]);
    }

    /** @param list<int> $ids */
    private function writeOrder(array $ids): void
    {
        foreach ($ids as $i => $id) {
            $this->db->execute('UPDATE test_menu_tree SET sort_order = ? WHERE node_id = ?', [$i + 1, $id]);
        }
    }

    private function recordItem(int $domainId, string $code, ?SiteMutationContext $context): void
    {
        $context?->changed('menu:' . rawurlencode($code), 'menu', SiteMutationFingerprint::hash($this->item($domainId, $code) ?? []));
    }

    /** @param list<string|null> $parents */
    private function recordChildren(int $domainId, array $parents, ?SiteMutationContext $context): void
    {
        foreach ($parents as $parent) {
            $context?->changed(
                $parent === null ? 'menu_children:root' : 'menu_children:' . $parent,
                'menu_children',
                SiteMutationFingerprint::hash(array_map(static fn (array $r): string => (string) $r['path_code'], $this->childRows($domainId, $parent)))
            );
        }
    }
}
