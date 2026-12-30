<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor;

use Mublo\Service\AI\AiAssetService;
use Mublo\Enum\Block\BlockPosition;
use Mublo\Contract\Block\BlockMutationInterface;
use Mublo\Contract\Block\BlockPageQueryInterface;
use Mublo\Contract\Block\BlockRowSnapshot;
use Mublo\Contract\Board\BoardGroupQueryInterface;
use Mublo\Contract\Board\BoardManagementInterface;
use Mublo\Contract\Menu\MenuItemDescriptor;
use Mublo\Contract\Menu\MenuItemQueryInterface;
use Mublo\Contract\Menu\MenuPlacementDescriptor;
use Mublo\Contract\Menu\MenuTreeManagementInterface;
use Mublo\Core\Block\BlockDisplayOptions;
use Mublo\Core\Block\BlockRegistry;
use Mublo\Contract\SiteEditor\SiteEditorSnapshotSectionInterface;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Service\Block\BlockRowService;
use Mublo\Service\Domain\DomainSettingsService;
use Mublo\Service\AI\HtmlBlockAiPolicy;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\Menu\MenuListOperationHandler;
use Mublo\Service\SiteEditor\Page\PageOperationHandler;
use Mublo\Service\SiteEditor\Site\SiteConfigOperationHandler;
use Mublo\Service\Frame\DomainFrameService;
use Mublo\Contract\Frame\FrameDraftInterface;
use Mublo\Core\Rendering\ThemeSkinPolicy;
use Mublo\Service\Member\Policy\PolicyDraftBuilder;
use Mublo\Service\Member\PolicyService;

/**
 * 변경안을 쓰기 위한 사이트 요약(snapshot) — 앱의 AI 가 이것만 보고 변경안을 만든다.
 *
 * 담는 것: 사이트 리비전, 화면 설정, 블록 자리별 행, 블록 페이지, 메인 메뉴 트리, 게시판·그룹(있으면),
 * 쓸 수 있는 도구와 선택지, 콘텐츠 타입 규격. 운영 비밀값(관리자 메일·추적 스크립트 등)은 담지 않는다.
 */
final class SiteSnapshotBuilder
{
    private const MAIN_ONLY_MENU = '__index__';
    /** menu_lists.items 에 싣는 메뉴 항목 수. 목록에 든 항목은 넘쳐도 모두 싣는다. */
    private const MAX_MENU_ITEMS = 200;

    public function __construct(
        private readonly SiteEditEngine $engine,
        private readonly DomainSettingsService $settings,
        private readonly BlockMutationInterface $blocks,
        private readonly BlockPageQueryInterface $pages,
        private readonly MenuTreeManagementInterface $tree,
        private readonly BlockColumnBuilder $columns,
        private readonly ContractRegistry $contracts,
        // 없으면 assets 는 빈 목록이다(site.images 로 고를 이미지가 없다).
        private readonly ?AiAssetService $assets = null,
        // 없으면 frames 를 싣지 않는다.
        private readonly ?DomainFrameService $frames = null,
        private readonly ?FrameDraftInterface $frameDrafts = null,
        // 없으면 policies·policy_facts 를 싣지 않는다.
        private readonly ?PolicyService $policies = null,
        private readonly ?PolicyDraftBuilder $policyDrafts = null,
        // 없으면 menu_lists 를 싣지 않는다.
        private readonly ?MenuItemQueryInterface $menuItems = null
    ) {
    }

    /** @return array<string, mixed> */
    public function build(int $domainId, SiteEditActor $actor): array
    {
        $placements = $this->tree->listPlacements($domainId);
        return [
            'protocol_version' => SiteEditProtocol::VERSION,
            'site_revision' => $this->engine->currentSiteRevision($domainId),
            'site' => [
                'config' => SiteConfigOperationHandler::pick($this->settings->getSiteConfig($domainId), SiteConfigOperationHandler::SITE_FIELDS),
                'company' => SiteConfigOperationHandler::pick($this->settings->getCompanyConfig($domainId), SiteConfigOperationHandler::COMPANY_FIELDS),
                'seo' => SiteConfigOperationHandler::pick($this->settings->getSeoConfig($domainId), SiteConfigOperationHandler::SEO_FIELDS),
                'theme' => SiteConfigOperationHandler::pick($this->settings->getThemeConfig($domainId), SiteConfigOperationHandler::THEME_FIELDS),
                'images' => array_map(
                    static fn (mixed $path): ?string => is_string($path) && $path !== '' ? $path : null,
                    SiteConfigOperationHandler::pick($this->settings->getSeoConfig($domainId), array_keys(SiteConfigOperationHandler::IMAGE_FIELDS))
                ),
            ],
            // site.images 로 고를 수 있는 AI 자산 이미지(최근 50개). 픽셀은 싣지 않는다.
            'assets' => $this->assets?->listImages($domainId) ?? [],
            // 헤더·푸터 현재 내용(frame.update 로 고칠 원문)과 쓸 수 있는 템플릿 토큰.
            ...($this->frames !== null ? ['frames' => $this->frames($domainId)] : []),
            // 약관 목록(본문 없이)과 표준 초안에 비어 있는 회사 정보 — policy.update·policy.add, company.update 로 채울 것.
            ...($this->policies !== null ? ['policies' => $this->policies($domainId)] : []),
            ...($this->policyDrafts !== null ? ['policy_facts' => ['missing' => $this->policyFacts($domainId)]] : []),
            'blocks' => $this->blocks($domainId, $placements),
            'menus' => array_map([$this, 'menu'], $placements),
            // 푸터·유틸리티 메뉴의 지금 목록과 넣을 수 있는 메뉴 항목 — menu_list.update.
            ...($this->menuItems !== null ? ['menu_lists' => $this->menuLists($this->menuItems->listItems($domainId))] : []),
            'boards' => $this->boards($domainId),
            'extensions' => $this->extensions($domainId),
            'tools' => $this->engine->availableTools($domainId, $actor),
            'content_types' => $this->contentTypes($domainId),
            // 칸 display 의 키별 값 범위 — 타입의 display 목록에 있는 키만 쓴다.
            'display_fields' => BlockDisplayOptions::describe(array_fill_keys(array_keys(BlockDisplayOptions::KEYS_BY_CAPABILITY), true)),
        ];
    }

    /**
     * 약관 — 본문은 크므로 글자 수만. is_placeholder 는 도메인을 만들 때 넣은 기본 껍데기 그대로인지.
     *
     * @return list<array<string, mixed>>
     */
    private function policies(int $domainId): array
    {
        return array_map(fn (\Mublo\Entity\Member\Policy $p): array => [
            'policy_id' => $p->getPolicyId(),
            'type' => $p->getPolicyType()->value,
            'slug' => $p->getSlug(),
            'title' => $p->getPolicyTitle(),
            'version' => $p->getPolicyVersion(),
            'is_active' => $p->isActive(),
            'is_required' => $p->isRequired(),
            'show_in_register' => $p->showInRegister(),
            'chars' => mb_strlen(trim(strip_tags($p->getPolicyContent()))),
            'is_placeholder' => $this->policies?->isPlaceholder($p) ?? false,
            'standard_draft' => PolicyDraftBuilder::supports($p->getPolicyType()),
        ], $this->policies?->getAllByDomain($domainId) ?? []);
    }

    /** @return list<array{field:string,label:string}> */
    private function policyFacts(int $domainId): array
    {
        try {
            return $this->policyDrafts?->missingFacts($domainId) ?? [];
        } catch (\Throwable $e) {
            error_log('[SiteSnapshot] policy facts failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * 헤더·푸터 — 게시본이 있으면 그 원문, 없으면 지금 프레임 스킨의 시드(편집 출발점). 스크립트 본문은 싣지 않는다.
     *
     * @return array<string, mixed>
     */
    private function frames(int $domainId): array
    {
        $skin = ThemeSkinPolicy::resolveExisting('frame', $this->settings->getThemeConfig($domainId)['frame'] ?? null);
        $frames = [];
        foreach (DomainFrameService::PARTS as $part) {
            $row = $this->frames?->get($domainId, $part);
            $published = ($row['status'] ?? null) === 'published' && trim((string) ($row['html'] ?? '')) !== '';
            $html = $published ? (string) $row['html'] : DomainFrameService::loadSeed($skin, $part)['html'];
            $css = $published ? (string) ($row['css'] ?? '') : '';
            $draft = trim((string) ($row['draft_html'] ?? ''));
            $frames[$part] = [
                'source' => $published ? 'override' : 'skin',
                'skin' => $skin,
                'html' => $html,
                'css' => $css,
                'has_js' => $published && trim((string) ($row['js'] ?? '')) !== '',
                'has_unpublished_draft' => $draft !== '' && (!$published
                    || $row['draft_html'] !== $row['html'] || $row['draft_css'] !== $row['css'] || $row['draft_js'] !== $row['js']),
                'chars' => mb_strlen($html) + mb_strlen($css),
            ];
        }
        $frames['tokens'] = $this->frameDrafts?->tokens($domainId) ?? [];
        return $frames;
    }

    /**
     * 확장이 등록한 스냅샷 덩어리(SiteEditorSnapshotSectionInterface) — key → 데이터. 없으면 빈 객체.
     *
     * 한 확장이 실패해도 나머지 스냅샷은 그대로 낸다.
     */
    private function extensions(int $domainId): array|\stdClass
    {
        $sections = [];
        foreach ($this->contracts->keys(SiteEditorSnapshotSectionInterface::class) as $name) {
            try {
                $section = $this->contracts->get(SiteEditorSnapshotSectionInterface::class, $name);
                if (!$section instanceof SiteEditorSnapshotSectionInterface || preg_match('/^[a-z0-9_]{1,40}$/D', $section->key()) !== 1) {
                    continue;
                }
                $sections[$section->key()] = $section->snapshot($domainId);
            } catch (\Throwable) {
                continue;
            }
        }
        ksort($sections);
        return $sections === [] ? new \stdClass() : $sections;
    }

    /**
     * @param list<MenuPlacementDescriptor> $placements
     * @return array{positions:list<string>,slots:list<array<string,mixed>>,pages:list<array<string,mixed>>}
     */
    private function blocks(int $domainId, array $placements): array
    {
        $menuCodes = array_values(array_unique([self::MAIN_ONLY_MENU, ...array_map(static fn (MenuPlacementDescriptor $p): string => $p->menuCode, $placements)]));
        $slots = [];
        foreach (BlockRowService::VALID_POSITIONS as $position) {
            foreach ([null, ...$menuCodes] as $menu) {
                $rows = $this->blocks->listPositionRows($domainId, $position, $menu);
                // 전역 자리는 비어 있어도 싣는다 — 새 행을 넣을 자리다. 메뉴 자리는 행이 있을 때만.
                // index(메인 화면 본문)는 메뉴 범위가 없다.
                if ($menu !== null && ($rows === [] || $position === BlockPosition::INDEX->value)) {
                    continue;
                }
                $slots[] = [
                    'slot' => $menu === null ? ['position' => $position] : ['position' => $position, 'menu' => $menu],
                    'rows' => array_map(fn (BlockRowSnapshot $row): array => $this->row($domainId, $row), $rows),
                ];
            }
        }
        $pages = [];
        foreach ($this->pages->listByDomain($domainId) as $page) {
            $pages[] = [
                'slot' => ['page_id' => $page->getPageId()],
                'page_code' => $page->getPageCode(),
                'title' => $page->getPageTitle(),
                'url' => $page->getUrl(),
                'is_active' => $page->isActive(),
                'settings' => PageOperationHandler::pick($page),
                'rows' => array_map(fn (BlockRowSnapshot $row): array => $this->row($domainId, $row), $this->blocks->listPageRows($domainId, $page->getPageId())),
            ];
        }
        return ['positions' => BlockRowService::VALID_POSITIONS, 'slots' => $slots, 'pages' => $pages];
    }

    /** @return array<string, mixed> */
    private function row(int $domainId, BlockRowSnapshot $row): array
    {
        $columns = [];
        $hasInclude = false;
        foreach (array_values($row->columns) as $index => $column) {
            if (!is_array($column)) {
                continue;
            }
            $type = (string) ($column['content_type'] ?? '');
            $include = BlockColumnBuilder::isInclude($column);
            $hasInclude = $hasInclude || $include;
            $editable = !$include && $this->columns->isEditable($type);
            $entry = ['index' => $index, 'content_type' => $type, 'editable' => $editable];
            if ($editable) {
                $entry += $this->columns->describeColumn($domainId, $column);
            }
            $columns[] = $entry;
        }
        return [
            'row_id' => $row->rowId,
            'revision' => $row->revision,
            'admin_title' => (string) ($row->row['admin_title'] ?? ''),
            'is_active' => (bool) ($row->row['is_active'] ?? true),
            'sort_order' => (int) ($row->row['sort_order'] ?? 0),
            // include 칸이 든 행은 내용을 고칠 수 없고 이동·숨김·삭제는 최고관리자만.
            'has_include' => $hasInclude,
            'columns' => $columns,
        ];
    }

    /** @return array<string, mixed> */
    private function menu(MenuPlacementDescriptor $placement): array
    {
        $system = (int) ($placement->itemValues['is_system'] ?? 0) === 1;
        return [
            'placement_id' => $placement->placementId,
            'menu_code' => $placement->menuCode,
            'path_code' => $placement->pathCode,
            'parent_code' => $placement->parentCode,
            'depth' => $placement->depth,
            'sort_order' => $placement->sortOrder,
            'label' => $placement->label,
            'url' => $placement->url,
            'is_active' => (bool) ($placement->itemValues['is_active'] ?? true),
            // 시스템·확장 메뉴는 이름·표시 여부만 고칠 수 있고, 시스템 메뉴는 뺄 수 없다.
            'system' => $system,
            'locked' => $system || (string) ($placement->itemValues['provider_type'] ?? 'core') !== 'core',
        ];
    }

    /**
     * @param list<MenuItemDescriptor> $items
     * @return array{footer:list<int>,utility:list<int>,items:list<array<string,mixed>>,truncated:bool}
     */
    private function menuLists(array $items): array
    {
        $lists = MenuListOperationHandler::lists($items);
        $listed = [];
        foreach ([...$lists['footer'], ...$lists['utility']] as $item) {
            $listed[$item->itemId] = $item;
        }
        $others = array_values(array_filter($items, static fn (MenuItemDescriptor $i): bool => $i->isActive() && !isset($listed[$i->itemId])));
        $room = max(0, self::MAX_MENU_ITEMS - count($listed));
        $ids = static fn (array $list): array => array_map(static fn (MenuItemDescriptor $i): int => $i->itemId, $list);
        return [
            'footer' => $ids($lists['footer']),
            'utility' => $ids($lists['utility']),
            'items' => array_map(static fn (MenuItemDescriptor $i): array => [
                'item_id' => $i->itemId,
                'menu_code' => $i->menuCode,
                'label' => $i->label,
                'url' => $i->url,
                'visibility' => (string) ($i->values['visibility'] ?? 'all'),
                'is_active' => $i->isActive(),
                'pair_code' => $i->pairCode(),
            ], [...array_values($listed), ...array_slice($others, 0, $room)]),
            'truncated' => count($others) > $room,
        ];
    }

    /** @return array{groups:list<array<string,mixed>>,boards:list<array<string,mixed>>}|null 게시판 기능이 없으면 null */
    private function boards(int $domainId): ?array
    {
        if (!$this->contracts->has(BoardManagementInterface::class) || !$this->contracts->has(BoardGroupQueryInterface::class)) {
            return null;
        }
        /** @var BoardManagementInterface $boards */
        $boards = $this->contracts->resolve(BoardManagementInterface::class);
        /** @var BoardGroupQueryInterface $groups */
        $groups = $this->contracts->resolve(BoardGroupQueryInterface::class);
        $boardFields = ['board_description', 'list_level', 'read_level', 'write_level', 'comment_level', 'download_level',
            'board_skin', 'per_page', 'notice_count', 'use_secret', 'use_comment', 'use_reaction', 'use_link', 'use_file'];
        $list = [];
        foreach ($boards->listBoards($domainId) as $board) {
            if ((int) ($board->values['domain_id'] ?? $domainId) !== $domainId) {
                continue; // 다른 사이트의 전역 게시판은 이 사이트에서 고칠 수 없다
            }
            $list[] = [
                'board_id' => $board->boardId,
                'board_slug' => $board->slug,
                'board_name' => $board->name,
                'group_id' => $board->groupId,
                'is_active' => $board->active,
                'article_count' => $board->articleCount,
                'url' => '/board/' . $board->slug,
                'settings' => array_intersect_key($board->values, array_flip($boardFields)),
            ];
        }
        return [
            'groups' => array_map(static fn ($g): array => ['group_id' => $g->groupId, 'group_slug' => $g->slug, 'group_name' => $g->name, 'is_active' => $g->active], $groups->listGroups($domainId)),
            'boards' => $list,
        ];
    }

    /**
     * 블록 칸 아이템 검색(상품처럼 snapshot 에 다 싣지 못하는 것).
     *
     * @return array{content_type: string, query: string, items: list<array{id: string, label: string}>}
     */
    public function contentItems(int $domainId, string $type, string $query, int $limit): array
    {
        return ['content_type' => $type, 'query' => $query, 'items' => $this->columns->searchItems($domainId, $type, $query, $limit)];
    }

    /** @return list<array<string, mixed>> */
    private function contentTypes(int $domainId): array
    {
        $types = [['content_type' => 'html', 'editable' => true, 'note' => '정적 HTML·CSS 만(스크립트 불가). 칸 명세는 html_draft{request, html, css}, 제목 줄은 title.', 'rules' => HtmlBlockAiPolicy::rules()]];
        foreach (array_keys(BlockRegistry::getContentTypes()) as $type) {
            $type = (string) $type;
            if ($type === 'html') {
                continue;
            }
            $types[] = $this->columns->describeType($domainId, $type) ?? ['content_type' => $type, 'editable' => false];
        }
        return $types;
    }
}
