<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Menu;

use Mublo\Contract\Menu\MenuItemDescriptor;
use Mublo\Contract\Menu\MenuItemQueryInterface;
use Mublo\Contract\Menu\MenuManagementInterface;
use Mublo\Contract\Site\SiteProvisioningInterface;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Core\Result\Result;
use Mublo\Service\SiteEditor\ReferenceResolver;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * menu_list.update 도구 — 푸터·유틸리티 메뉴에 나오는 항목과 순서를 바꾼다. 메인 메뉴 트리는 그대로다.
 *
 * target {list: "footer"|"utility"}, input {items: [메뉴 항목 ID | {label, url, target?, visibility?}]}
 *
 * - items 는 목록 전체다. 빠진 항목은 그 목록에서만 빠지고 메뉴 항목은 남는다. 객체를 주면 새 항목을 만들어 넣는다.
 * - 짝 메뉴(pair_code — 로그인·로그아웃)는 관리자 화면과 같이 함께 들어간다.
 * - 바뀐 항목만 저장하고 항목(menu:코드) 단위로 기록한다. 되돌리기와 동시 수정 확인은 menu.* 와 같은 자원을 쓴다.
 */
final class MenuListOperationHandler implements SiteEditorOperationHandlerInterface
{
    public const TOOL = 'menu_list.update';

    /** 목록 이름 → [표시 여부 컬럼, 순서 컬럼] */
    private const LISTS = [
        'footer' => ['show_in_footer', 'footer_order'],
        'utility' => ['show_in_utility', 'utility_order'],
    ];
    private const NEW_ITEM_FIELDS = ['label', 'url', 'target', 'visibility'];
    private const MAX_ITEMS = 50;

    public function __construct(
        private readonly MenuItemQueryInterface $items,
        private readonly MenuManagementInterface $menus,
        private readonly SiteProvisioningInterface $provisioning,
        private readonly MenuOperationHandler $menuHandler
    ) {
    }

    public function supports(string $tool, array $operation, SiteEditContext $context): bool
    {
        return $tool === self::TOOL;
    }

    public function priority(): int
    {
        return 0;
    }

    /**
     * 목록 이름 → 지금 그 목록에 든 항목, 순서대로. 꺼 둔(is_active 0) 항목도 든다.
     *
     * @param list<MenuItemDescriptor> $items
     * @return array{footer:list<MenuItemDescriptor>,utility:list<MenuItemDescriptor>}
     */
    public static function lists(array $items): array
    {
        return ['footer' => self::members($items, 'footer'), 'utility' => self::members($items, 'utility')];
    }

    public function validate(array $operation, SiteEditContext $context): array
    {
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];
        if (array_keys($target) !== ['list'] || !is_string($target['list']) || !isset(self::LISTS[$target['list']])) {
            throw $this->invalid('menu_list.update 의 target 은 {"list": "footer"} 나 {"list": "utility"} 입니다.');
        }
        $wanted = $input['items'] ?? null;
        if (array_keys($input) !== ['items'] || !is_array($wanted) || !array_is_list($wanted) || count($wanted) > self::MAX_ITEMS) {
            throw $this->invalid('menu_list.update 의 input 은 {items: [목록 전체]} 이고 ' . self::MAX_ITEMS . '개까지입니다.');
        }
        $known = $this->byId($context->domainId);
        $seen = [];
        foreach ($wanted as $entry) {
            if (ReferenceResolver::containsReference($entry)) {
                continue;
            }
            if (is_array($entry)) {
                if (!is_string($entry['label'] ?? null) || !is_string($entry['url'] ?? null)) {
                    throw $this->invalid('새 메뉴 항목에는 label 과 url 이 필요합니다.');
                }
                $this->menuHandler->assertValues($entry, self::NEW_ITEM_FIELDS);
                continue;
            }
            if (!is_int($entry) || $entry <= 0 || isset($seen[$entry])) {
                throw $this->invalid('items 는 겹치지 않는 메뉴 항목 ID(양의 정수)나 {label, url} 입니다.');
            }
            if (!isset($known[$entry])) {
                throw SiteEditRejection::of(SiteEditErrorCode::TARGET_NOT_FOUND, "메뉴 항목 {$entry} 를 찾을 수 없습니다.", 'menu_item:' . $entry);
            }
            $seen[$entry] = true;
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
            throw new \LogicException('menu_list.update must run inside a site mutation context.');
        }
        $operation = $this->validate($operation, $context);
        $domainId = $context->domainId;
        $list = (string) $operation['target']['list'];
        [$flag, $orderField] = self::LISTS[$list];

        $created = [];
        $wanted = [];
        foreach ($operation['input']['items'] as $entry) {
            if (is_array($entry)) {
                $entry = (int) $this->ensure($this->provisioning->createMenuItem($domainId, $entry + ['provider_type' => 'core'], $mutation))->get('item_id');
                $created[$entry] = true;
            }
            $wanted[] = $entry;
        }

        $known = $this->byId($domainId);
        [$wanted, $warnings] = $this->withPairs($wanted, $known);
        $changes = [];
        foreach ($known as $id => $item) {
            if (!in_array($id, $wanted, true) && (int) ($item->values[$flag] ?? 0) === 1) {
                $changes[] = $this->change($domainId, $item, [$flag => 0, $orderField => 0], false, $mutation);
            }
        }
        // 앞에서부터 순서가 커지게만 맞춘다 — 자리가 그대로인 항목은 건드리지 않는다.
        $last = 0;
        foreach ($wanted as $id) {
            $item = $known[$id];
            $listed = (int) ($item->values[$flag] ?? 0) === 1;
            $order = (int) ($item->values[$orderField] ?? 0);
            if (!$listed || $order <= $last) {
                $order = $last + 1;
                $changes[] = $this->change($domainId, $item, [$flag => 1, $orderField => $order], isset($created[$id]), $mutation);
            }
            $last = $order;
        }

        // 미리보기 화면용 최종 목록. 되돌리기 대상이 아니다. 새 항목의 ID 는 롤백되므로 0 으로 둔다.
        $changes[] = [
            'resource_id' => 'menu_list:' . $list,
            'resource_type' => 'menu_list',
            'restore_phase' => 0,
            'before' => ['preview_only' => true],
            'after' => ['items' => array_map(static fn (MenuItemDescriptor $item): array => [
                'item_id' => isset($created[$item->itemId]) ? 0 : $item->itemId,
                'menu_code' => $item->menuCode,
                'label' => $item->label,
                'url' => $item->url,
            ] + $item->values, self::members($this->items->listItems($domainId), $list))],
        ];
        return new SiteEditorOperationResult(['list' => $list, 'item_ids' => $wanted], $changes, $warnings);
    }

    /**
     * 켜져 있는 짝 메뉴가 빠졌으면 바로 뒤에 넣는다.
     *
     * @param list<int> $wanted
     * @param array<int, MenuItemDescriptor> $known
     * @return array{list<int>, list<string>}
     */
    private function withPairs(array $wanted, array $known): array
    {
        $result = [];
        $added = [];
        foreach ($wanted as $id) {
            $result[] = $id;
            $pair = $known[$id]->pairCode();
            foreach ($pair === null ? [] : $known as $mateId => $mate) {
                if ($mate->pairCode() === $pair && $mate->isActive() && !in_array($mateId, $wanted, true) && !in_array($mateId, $result, true)) {
                    $result[] = $mateId;
                    $added[] = $mate->label;
                }
            }
        }
        return [$result, $added === [] ? [] : ['짝 메뉴는 함께 넣고 뺍니다. 함께 넣은 메뉴: ' . implode(', ', $added)]];
    }

    /**
     * @param array<string, int> $values
     * @return array<string, mixed>
     */
    private function change(int $domainId, MenuItemDescriptor $item, array $values, bool $created, \Mublo\Contract\Site\SiteMutationContext $mutation): array
    {
        $this->ensure($this->menus->updateMenu($domainId, $item->itemId, $values, $mutation));
        return MenuOperationHandler::itemChange(
            $item->menuCode,
            $item->itemId,
            $created ? null : MenuOperationHandler::restorable($item->label, $item->url, $item->values)
        );
    }

    /**
     * @param list<MenuItemDescriptor> $items
     * @return list<MenuItemDescriptor>
     */
    private static function members(array $items, string $list): array
    {
        [$flag, $order] = self::LISTS[$list];
        $members = array_values(array_filter($items, static fn (MenuItemDescriptor $i): bool => (int) ($i->values[$flag] ?? 0) === 1));
        usort($members, static fn (MenuItemDescriptor $a, MenuItemDescriptor $b): int =>
            [(int) ($a->values[$order] ?? 0), $a->itemId] <=> [(int) ($b->values[$order] ?? 0), $b->itemId]);
        return $members;
    }

    /** @return array<int, MenuItemDescriptor> */
    private function byId(int $domainId): array
    {
        $byId = [];
        foreach ($this->items->listItems($domainId) as $item) {
            $byId[$item->itemId] = $item;
        }
        return $byId;
    }

    /** @throws SiteEditorOperationRejectedException */
    private function ensure(Result $result): Result
    {
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage());
        }
        return $result;
    }

    private function invalid(string $message): SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, $message);
    }
}
