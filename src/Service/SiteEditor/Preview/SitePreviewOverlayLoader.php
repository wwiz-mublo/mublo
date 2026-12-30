<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Preview;

use Mublo\Contract\Block\BlockMutationInterface;
use Mublo\Contract\Block\BlockPageMutationInterface;
use Mublo\Contract\Block\BlockReadOverlayInterface;
use Mublo\Contract\Block\BlockRowSnapshot;
use Mublo\Contract\Board\BoardDescriptor;
use Mublo\Contract\Board\BoardGroupDescriptor;
use Mublo\Contract\Board\BoardGroupQueryInterface;
use Mublo\Contract\Board\BoardGroupReadOverlayInterface;
use Mublo\Contract\Board\BoardManagementInterface;
use Mublo\Contract\Board\BoardReadOverlayInterface;
use Mublo\Contract\Menu\MenuReadOverlayInterface;
use Mublo\Contract\Menu\MenuTreeEntry;
use Mublo\Contract\Menu\MenuTreeManagementInterface;
use Mublo\Contract\Site\ThemeReadOverlayInterface;
use Mublo\Contract\Site\ThemeReadSnapshot;
use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Core\Context\Context;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Core\Result\Result;
use Mublo\Entity\Block\BlockPage;
use Mublo\Enum\Block\BlockPosition;
use Mublo\Service\Block\BlockPageReadOverlay;
use Mublo\Service\Block\BlockRenderService;
use Mublo\Service\Frame\DomainFrameService;
use Mublo\Service\Frame\FrameReadOverlay;

/**
 * 변경 묶음의 미리보기 최종 상태를 이번 요청의 read overlay 로 등록한다 — 운영 DB 는 건드리지 않는다.
 *
 * 미리보기 상태(SiteEditEngine::previewState)는 바뀐 자원의 최종 모습만 담는다. 이 클래스가 운영 값 위에
 * 그것을 덧씌워 렌더러가 읽는 완전한 목록(블록 행·블록 페이지·메뉴 트리·게시판·그룹·사이트 설정)을 만든다.
 *
 * - 블록: 이번 요청이 그릴 범위(위치 × 현재 메뉴 × 메인 화면 여부)마다, 전역·현재 메뉴·메인 전용 자리를
 *   합친 행 목록을 등록한다. 바뀐 자리는 미리보기 값, 나머지는 운영 값이다.
 * - 아직 저장되지 않은 행·페이지·메뉴 배치·게시판·그룹은 ID 0 또는 음수 임시 ID 로 둔다(롤백된 ID 를 쓰지 않는다).
 *   새 페이지에 넣은 행은 그 페이지의 임시 ID 로 등록한다.
 * - 하나라도 등록하지 못하면 모두 지우고 Context 를 운영 값으로 돌린 뒤 사유를 돌려준다. 반쯤 미리보기인 화면을 보여 주지 않는다.
 */
final class SitePreviewOverlayLoader
{
    /** BlockRowRepository::POSITION_MENU_MAIN_ONLY — 메인 화면에서만 보이는 행. */
    public const MAIN_ONLY_MENU = '__index__';

    /**
     * @param \Closure(Context): void $reapplyContext Context 를 테마 overlay 기준으로 다시 계산한다(ContextBuilder::reapplyThemeOverlay)
     */
    public function __construct(
        private readonly BlockReadOverlayInterface $blocks,
        private readonly MenuReadOverlayInterface $menus,
        private readonly ThemeReadOverlayInterface $theme,
        private readonly BoardReadOverlayInterface $boards,
        private readonly BoardGroupReadOverlayInterface $groups,
        private readonly BlockMutationInterface $blockRows,
        private readonly MenuTreeManagementInterface $tree,
        private readonly ContractRegistry $contracts,
        private readonly \Closure $reapplyContext,
        // 없으면 블록 페이지 미리보기를 하지 않는다(페이지를 바꾼 묶음은 미리보기 실패로 알린다).
        private readonly ?BlockPageReadOverlay $pageOverlay = null,
        private readonly ?BlockPageMutationInterface $pages = null,
        private readonly ?BlockRenderService $renderer = null,
        // 없으면 헤더·푸터를 바꾼 묶음은 미리보기 실패로 알린다.
        private readonly ?FrameReadOverlay $frames = null
    ) {
    }

    /** @var list<SiteEditorPreviewOverlayInterface> 이번 요청에 값을 등록한 확장 overlay */
    private array $loadedExtensions = [];

    /**
     * @param array<string, mixed> $state SiteEditEngine::previewState()['state']
     * @return list<string> 등록하지 못한 사유. 비어 있으면 성공
     */
    public function load(int $domainId, array $state, Context $context): array
    {
        $resources = is_array($state['resources'] ?? null) ? $state['resources'] : [];
        $original = $context->getDomainInfo();
        $errors = [];
        try {
            $pageIds = $this->loadPages($domainId, $resources);
            $errors = [
                ...$this->loadConfig($domainId, $resources, $context),
                ...$this->loadBlocks($domainId, $resources, $context, $pageIds),
                ...$this->loadMenu($domainId, $resources),
                ...$this->loadMenuLists($domainId, $resources),
                ...$this->loadBoards($domainId, $resources),
                ...$this->loadFrames($domainId, $resources),
                ...$this->loadExtensions($domainId, $resources),
            ];
        } catch (\Throwable $e) {
            $errors[] = '미리보기를 만들지 못했습니다: ' . $e->getMessage();
        }
        if ($errors === []) {
            // 바뀌지 않은 블록도 미리보기 데이터(게시판·FAQ 등)로 그려야 한다.
            $this->renderer?->bypassCacheForRequest();
        } else {
            $this->clear();
            if ($original !== null && $context->getDomainInfo() !== $original) {
                $context->setDomainInfo($original);
                ($this->reapplyContext)($context);
            }
        }
        return $errors;
    }

    public function clear(): void
    {
        $this->blocks->clear();
        $this->menus->clear();
        $this->theme->clear();
        $this->boards->clear();
        $this->groups->clear();
        $this->pageOverlay?->clear();
        $this->frames?->clear();
        foreach ($this->loadedExtensions as $overlay) {
            $overlay->clear();
        }
        $this->loadedExtensions = [];
    }

    /**
     * 확장이 등록한 미리보기 overlay 에 그 확장이 맡은 자원만 넘긴다.
     *
     * @param array<string, mixed> $resources
     * @return list<string>
     */
    private function loadExtensions(int $domainId, array $resources): array
    {
        $byType = [];
        foreach ($resources as $id => $resource) {
            if (is_array($resource) && is_string($resource['resource_type'] ?? null)) {
                $byType[$resource['resource_type']][(string) $id] = $resource;
            }
        }
        $errors = [];
        foreach ($this->contracts->keys(SiteEditorPreviewOverlayInterface::class) as $key) {
            $overlay = $this->contracts->get(SiteEditorPreviewOverlayInterface::class, $key);
            if (!$overlay instanceof SiteEditorPreviewOverlayInterface) {
                continue;
            }
            $mine = [];
            foreach ($overlay->resourceTypes() as $type) {
                $mine += $byType[$type] ?? [];
            }
            if ($mine === []) {
                continue;
            }
            $this->loadedExtensions[] = $overlay;
            $errors = [...$errors, ...$this->failure($overlay->load($domainId, $mine))];
        }
        return $errors;
    }

    /**
     * 바뀌었거나 새로 만든 블록 페이지를 등록한다.
     *
     * @param array<string, mixed> $resources
     * @return array<int, int> 롤백된 새 페이지 ID → 음수 임시 ID
     */
    private function loadPages(int $domainId, array $resources): array
    {
        $pages = [];
        $ids = [];
        $draft = 0;
        foreach ($resources as $id => $resource) {
            $after = $resource['after'] ?? null;
            if (($resource['resource_type'] ?? null) !== 'block_page' || !is_array($after) || !is_array($after['values'] ?? null)
                || preg_match('/^block_page:([1-9][0-9]*)$/D', (string) $id, $m) !== 1) {
                continue;
            }
            if ($this->pageOverlay === null || $this->pages === null) {
                throw new \LogicException('블록 페이지 미리보기를 쓸 수 없습니다.');
            }
            $pageId = (int) $m[1];
            $created = ($resource['created'] ?? false) === true;
            $live = $created ? null : $this->pages->getPage($domainId, $pageId);
            if (!$created && $live === null) {
                continue;
            }
            $previewId = $created ? --$draft : $pageId;
            $ids[$pageId] = $previewId;
            $pages[] = BlockPage::fromArray(array_replace(
                $live?->toArray() ?? [],
                $after['values'],
                ['page_id' => $previewId, 'domain_id' => $domainId, 'page_code' => (string) ($after['page_code'] ?? $live?->getPageCode() ?? ''), 'is_deleted' => false]
            ));
        }
        if ($pages !== []) {
            $this->pageOverlay?->replacePages($domainId, $pages);
        }
        return $ids;
    }

    /**
     * @param array<string, mixed> $resources
     * @return list<string>
     */
    private function loadConfig(int $domainId, array $resources, Context $context): array
    {
        $site = $resources['config:site']['after']['values'] ?? null;
        $company = $resources['config:company']['after']['values'] ?? null;
        $seo = $resources['config:seo']['after']['values'] ?? null;
        $theme = $resources['config:theme']['after']['values'] ?? null;
        if (!is_array($site) && !is_array($company) && !is_array($seo) && !is_array($theme)) {
            return [];
        }
        $domain = $context->getDomainInfo();
        if ($domain === null || $domain->getDomainId() !== $domainId) {
            return ['사이트 설정 미리보기를 이 사이트에 쓸 수 없습니다.'];
        }
        $errors = $this->failure($this->theme->replace(new ThemeReadSnapshot(
            $domainId,
            is_array($site) ? array_replace($domain->getSiteConfig(), $site) : $domain->getSiteConfig(),
            is_array($company) ? array_replace($domain->getCompanyConfig(), $company) : $domain->getCompanyConfig(),
            is_array($seo) ? array_replace($domain->getSeoConfig(), $seo) : $domain->getSeoConfig(),
            is_array($theme) ? array_replace($domain->getThemeConfig(), $theme) : $domain->getThemeConfig()
        )));
        if ($errors === []) {
            ($this->reapplyContext)($context);
        }
        return $errors;
    }

    /**
     * 헤더·푸터(frame:header·frame:footer) — 게시 상태면 변경안의 게시본을, 아니면 파일 스킨을 그리게 한다.
     *
     * @param array<string, mixed> $resources
     * @return list<string>
     */
    private function loadFrames(int $domainId, array $resources): array
    {
        $errors = [];
        foreach ($resources as $id => $resource) {
            if (!is_array($resource) || ($resource['resource_type'] ?? null) !== 'frame') {
                continue;
            }
            $part = substr((string) $id, strlen('frame:'));
            if (!in_array($part, DomainFrameService::PARTS, true)) {
                $errors[] = "헤더·푸터 미리보기 자원이 올바르지 않습니다: {$id}";
                continue;
            }
            if ($this->frames === null) {
                $errors[] = '이 사이트는 헤더·푸터 미리보기를 지원하지 않습니다.';
                break;
            }
            $after = $resource['after'] ?? null;
            $this->frames->replace($domainId, $part, is_array($after) && ($after['status'] ?? null) === 'published'
                ? ['html' => (string) ($after['html'] ?? ''), 'css' => (string) ($after['css'] ?? ''), 'js' => (string) ($after['js'] ?? '')]
                : null);
        }
        return $errors;
    }

    /**
     * @param array<string, mixed> $resources
     * @param array<int, int> $pageIds 새 페이지의 롤백된 ID → 임시 ID
     * @return list<string>
     */
    private function loadBlocks(int $domainId, array $resources, Context $context, array $pageIds = []): array
    {
        $created = [];
        $screens = [];
        $errors = [];
        foreach ($resources as $id => $resource) {
            $id = (string) $id;
            if (preg_match('/^block_row:([1-9][0-9]*)$/D', $id, $m) === 1 && ($resource['created'] ?? false) === true) {
                $created[(int) $m[1]] = true;
            }
        }
        foreach ($resources as $id => $resource) {
            $rows = $resource['after']['rows'] ?? null;
            if (!is_array($rows)) {
                continue;
            }
            if (preg_match('/^block_order:page:([1-9][0-9]*)$/D', (string) $id, $m) === 1) {
                $pageId = $pageIds[(int) $m[1]] ?? (int) $m[1];
                $errors = [...$errors, ...$this->failure($this->blocks->replacePageRows($domainId, $pageId, $this->snapshots($domainId, $rows, $created)))];
            } elseif (preg_match('/^block_order:screen:([a-z_]+)(?::menu:(.+))?$/D', (string) $id, $m) === 1) {
                $menu = isset($m[2]) ? rawurldecode($m[2]) : null;
                $screens[$m[1]][$menu ?? ''] = $rows;
            }
        }

        // 렌더러와 같은 기준으로 이번 요청의 범위를 정한다(FrontViewRenderer).
        $menuCode = $context->getCurrentMenuCode();
        $isMainScreen = rtrim($context->getRequest()->getPath(), '/') === '';
        // 자리 키: '' = 전역 행, 메뉴 코드 = 그 메뉴 행, __index__ = 메인 전용 행.
        $slots = [''];
        if ($menuCode !== null && $menuCode !== '') {
            $slots[] = $menuCode;
        }
        if ($isMainScreen) {
            $slots[] = self::MAIN_ONLY_MENU;
        }
        $slots = array_values(array_unique($slots));

        foreach ($screens as $position => $changed) {
            // index(메인 화면 본문)는 메뉴 범위가 없고, 스킨이 메뉴 코드 없이 그린다(BlockHelper::index).
            $isIndex = (string) $position === BlockPosition::INDEX->value;
            $positionSlots = $isIndex ? [''] : $slots;
            if (array_intersect(array_keys($changed), $positionSlots) === []) {
                continue;
            }
            $rows = [];
            foreach ($positionSlots as $slot) {
                if (array_key_exists($slot, $changed)) {
                    $rows = [...$rows, ...$this->snapshots($domainId, $changed[$slot], $created)];
                } else {
                    $rows = [...$rows, ...$this->blockRows->listPositionRows($domainId, (string) $position, $slot === '' ? null : $slot)];
                }
            }
            usort($rows, static fn (BlockRowSnapshot $a, BlockRowSnapshot $b): int =>
                (int) ($a->row['sort_order'] ?? 0) <=> (int) ($b->row['sort_order'] ?? 0));
            $errors = [...$errors, ...$this->failure($this->blocks->replacePositionRows($domainId, (string) $position, $isIndex ? null : $menuCode, $isMainScreen, $rows))];
        }
        return $errors;
    }

    /**
     * @param list<mixed> $rows 미리보기 rowState 목록
     * @param array<int, true> $created 이 묶음이 만든(롤백된) 행 ID
     * @return list<BlockRowSnapshot>
     */
    private function snapshots(int $domainId, array $rows, array $created): array
    {
        $snapshots = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_array($row['row'] ?? null) || !is_array($row['columns'] ?? null)) {
                continue;
            }
            $rowId = (int) ($row['row_id'] ?? 0);
            $columns = array_values($row['columns']);
            if (isset($created[$rowId])) {
                // 롤백된 ID 는 운영 행이 아니다 — overlay 가 음수 임시 ID 를 준다.
                $rowId = 0;
                $columns = array_map(static function (mixed $column): mixed {
                    if (is_array($column)) {
                        unset($column['column_id'], $column['row_id']);
                    }
                    return $column;
                }, $columns);
            }
            $snapshots[] = new BlockRowSnapshot($rowId, $domainId, (int) ($row['revision'] ?? 0), $row['row'], $columns);
        }
        return $snapshots;
    }

    /**
     * @param array<string, mixed> $resources
     * @return list<string>
     */
    private function loadMenu(int $domainId, array $resources): array
    {
        $placements = $resources['menu_tree']['after']['placements'] ?? null;
        if (!is_array($placements)) {
            return [];
        }
        $live = [];
        foreach ($this->tree->listPlacements($domainId) as $placement) {
            $live[$placement->placementId] = true;
        }
        $labels = [];
        foreach ($placements as $row) {
            if (is_array($row) && is_string($row['path_code'] ?? null)) {
                $labels[$row['path_code']] = (string) ($row['label'] ?? '');
            }
        }
        $entries = [];
        foreach ($placements as $row) {
            if (!is_array($row) || !is_string($row['path_code'] ?? null) || $row['path_code'] === '') {
                continue;
            }
            $item = is_array($row['item'] ?? null) ? $row['item'] : [];
            $path = $row['path_code'];
            $names = [];
            $prefix = '';
            foreach (explode('>', $path) as $segment) {
                $prefix = $prefix === '' ? $segment : $prefix . '>' . $segment;
                $names[] = $labels[$prefix] ?? $segment;
            }
            $nodeId = (int) ($row['placement_id'] ?? 0);
            $entries[] = new MenuTreeEntry(
                isset($live[$nodeId]) ? $nodeId : 0,
                (string) ($row['menu_code'] ?? ''),
                $path,
                implode(' > ', $names),
                is_string($row['parent_code'] ?? null) ? $row['parent_code'] : null,
                (int) ($row['depth'] ?? 1),
                (int) ($row['sort_order'] ?? 0),
                (string) ($row['label'] ?? ''),
                isset($row['url']) ? (string) $row['url'] : null,
                isset($item['icon']) ? (string) $item['icon'] : null,
                (string) ($item['target'] ?? '_self'),
                (string) ($item['visibility'] ?? 'all'),
                (int) ($item['min_level'] ?? 0),
                isset($item['required_permission']) ? (string) $item['required_permission'] : null,
                (bool) ($item['show_on_pc'] ?? true),
                (bool) ($item['show_on_mobile'] ?? true),
                (bool) ($item['is_active'] ?? true),
                isset($item['provider_type']) ? (string) $item['provider_type'] : null,
                isset($item['provider_name']) ? (string) $item['provider_name'] : null,
                isset($item['pair_code']) ? (string) $item['pair_code'] : null
            );
        }
        return $this->failure($this->menus->replaceTree($domainId, $entries));
    }

    /**
     * @param array<string, mixed> $resources
     * @return list<string>
     */
    private function loadMenuLists(int $domainId, array $resources): array
    {
        $errors = [];
        foreach (['footer', 'utility'] as $list) {
            $items = $resources['menu_list:' . $list]['after']['items'] ?? null;
            if (is_array($items)) {
                array_push($errors, ...$this->failure($this->menus->replaceList($domainId, $list, array_values($items))));
            }
        }
        return $errors;
    }

    /**
     * @param array<string, mixed> $resources
     * @return list<string>
     */
    private function loadBoards(int $domainId, array $resources): array
    {
        $boardChanges = [];
        $groupChanges = [];
        foreach ($resources as $id => $resource) {
            $type = $resource['resource_type'] ?? null;
            $after = $resource['after'] ?? null;
            if (!is_array($after)) {
                continue;
            }
            if ($type === 'board' && preg_match('/^board:([1-9][0-9]*)$/D', (string) $id, $m) === 1) {
                $boardChanges[(int) $m[1]] = ['created' => ($resource['created'] ?? false) === true, 'after' => $after];
            } elseif ($type === 'board_group' && preg_match('/^board_group:([1-9][0-9]*)$/D', (string) $id, $m) === 1) {
                $groupChanges[(int) $m[1]] = ['created' => ($resource['created'] ?? false) === true, 'after' => $after];
            }
        }
        if ($boardChanges === [] && $groupChanges === []) {
            return [];
        }
        if (!$this->contracts->has(BoardManagementInterface::class) || !$this->contracts->has(BoardGroupQueryInterface::class)) {
            return ['게시판 미리보기를 쓸 수 없습니다(게시판 기능이 꺼져 있습니다).'];
        }
        /** @var BoardManagementInterface $management */
        $management = $this->contracts->resolve(BoardManagementInterface::class);
        /** @var BoardGroupQueryInterface $groupQuery */
        $groupQuery = $this->contracts->resolve(BoardGroupQueryInterface::class);

        // 새 그룹은 음수 임시 ID — 그 그룹에 넣은 게시판도 같은 음수 ID 를 쓴다.
        $groupIds = [];
        $groups = [];
        foreach ($groupQuery->listGroups($domainId) as $group) {
            $groups[$group->groupId] = $group;
        }
        $draft = 0;
        foreach ($groupChanges as $groupId => $change) {
            $after = $change['after'];
            $id = $change['created'] ? --$draft : $groupId;
            $groupIds[$groupId] = $id;
            $groups[$id] = new BoardGroupDescriptor(
                $id,
                (string) ($after['group_slug'] ?? ''),
                (string) ($after['group_name'] ?? ''),
                (bool) ($after['is_active'] ?? true),
                is_array($after['values'] ?? null) ? $after['values'] : []
            );
        }

        $boards = [];
        foreach ($management->listBoards($domainId) as $board) {
            $boards[$board->boardId] = $board;
        }
        $drafts = [];
        foreach ($boardChanges as $boardId => $change) {
            $after = $change['after'];
            $groupId = (int) ($after['group_id'] ?? 0);
            $board = new BoardDescriptor(
                $change['created'] ? 0 : $boardId,
                (string) ($after['board_slug'] ?? ''),
                (string) ($after['board_name'] ?? ''),
                $groupIds[$groupId] ?? $groupId,
                (bool) ($after['is_active'] ?? true),
                $change['created'] ? 0 : ($boards[$boardId]->articleCount ?? 0),
                is_array($after['values'] ?? null) ? $after['values'] : [],
                array_values(array_filter(is_array($after['category_ids'] ?? null) ? $after['category_ids'] : [], 'is_int'))
            );
            if ($change['created']) {
                $drafts[] = $board;
            } else {
                $boards[$boardId] = $board;
            }
        }

        return [
            ...$this->failure($this->groups->replaceGroups($domainId, array_values($groups))),
            ...$this->failure($this->boards->replaceBoards($domainId, [...array_values($boards), ...$drafts])),
        ];
    }

    /** @return list<string> */
    private function failure(Result $result): array
    {
        return $result->isSuccess() ? [] : [$result->getMessage()];
    }
}
