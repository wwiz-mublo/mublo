<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Fixture;

use Mublo\Contract\Block\HtmlBlockDraftInterface;
use Mublo\Contract\Frame\FrameDraftInterface;
use Mublo\Service\Frame\DomainFrameService;
use Mublo\Service\SiteEditor\Frame\FrameOperationHandler;
use Mublo\Service\SiteEditor\Frame\FrameResourceRestoreHandler;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Infrastructure\Database\Database;
use Mublo\Repository\SiteEditor\ChangeSetRepository;
use Mublo\Service\Block\BlockSkinService;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\Block\BlockOperationHandler;
use Mublo\Service\SiteEditor\Block\BlockResourceRestoreHandler;
use Mublo\Service\SiteEditor\Menu\MenuListOperationHandler;
use Mublo\Service\SiteEditor\Menu\MenuOperationHandler;
use Mublo\Service\SiteEditor\Menu\MenuResourceRestoreHandler;
use Mublo\Service\SiteEditor\Page\PageOperationHandler;
use Mublo\Service\SiteEditor\Page\PageResourceRestoreHandler;
use Mublo\Service\SiteEditor\Policy\PolicyOperationHandler;
use Mublo\Service\SiteEditor\Policy\PolicyResourceRestoreHandler;
use Mublo\Contract\SiteEditor\SiteImagePublisherInterface;
use Mublo\Service\SiteEditor\Site\SiteConfigOperationHandler;
use Mublo\Service\SiteEditor\Site\SiteConfigResourceRestoreHandler;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditEngine;
use Mublo\Service\SiteEditor\SiteEditHandlerRegistry;
use PHPUnit\Framework\Assert;

/**
 * 코어 도구 전부와 SQLite 저장 대역으로 엔진을 세운다. 패키지 도구는 ContractRegistry 로 더한다.
 */
final class SiteEditHarness
{
    public readonly Database $db;
    public readonly SqliteBlockStore $blocks;
    public readonly SqliteMenuStore $menus;
    public readonly SqlitePageStore $pages;
    public readonly SqliteSiteSettings $settings;
    public readonly SqliteMutationRecorder $recorder;
    public readonly SiteEditEngine $engine;
    public readonly SqliteFrameStore $frameStore;
    public readonly DomainFrameService $frames;
    public readonly SqlitePolicyStore $policies;

    public function __construct(
        ?ContractRegistry $registry = null,
        ?Database $db = null,
        ?BlockSkinService $skins = null,
        ?SiteImagePublisherInterface $images = null,
        ?FrameDraftInterface $frameDrafts = null
    )
    {
        $this->db = $db ?? SiteEditSqlite::create();
        $this->blocks = new SqliteBlockStore($this->db);
        $this->menus = new SqliteMenuStore($this->db);
        $this->pages = new SqlitePageStore($this->db, $this->blocks);
        $menuHandler = new MenuOperationHandler($this->menus, $this->menus, $this->menus);
        $this->settings = new SqliteSiteSettings($this->db);
        $this->recorder = new SqliteMutationRecorder($this->db);
        $this->frameStore = new SqliteFrameStore($this->db);
        $this->frames = SqliteFrameStore::service($this->db, $this->frameStore, $this->settings, $this->recorder);
        $this->policies = new SqlitePolicyStore($this->db, $this->settings, $this->recorder);
        $this->engine = new SiteEditEngine($this->db, new ChangeSetRepository($this->db), new SiteEditHandlerRegistry(
            new BlockOperationHandler($this->blocks, new BlockColumnBuilder($skins ?? self::skins([]), self::passThroughHtml(), $registry, $images)),
            new BlockResourceRestoreHandler($this->blocks, $this->blocks),
            $menuHandler,
            new MenuResourceRestoreHandler($this->menus, $this->menus, $this->menus),
            new SiteConfigOperationHandler($this->settings, $images),
            new SiteConfigResourceRestoreHandler($this->settings),
            new PageOperationHandler($this->pages, $menuHandler),
            new PageResourceRestoreHandler($this->pages),
            $registry,
            new FrameOperationHandler($this->frames, $this->settings, $frameDrafts ?? SqliteFrameStore::passThroughDraft()),
            new FrameResourceRestoreHandler($this->frames),
            new PolicyOperationHandler($this->policies->service, $this->policies->repository, $this->policies->drafts),
            new PolicyResourceRestoreHandler($this->policies->service),
            new MenuListOperationHandler($this->menus, $this->menus, $this->menus, $menuHandler)
        ), $this->recorder);
    }

    /** html 칸 — {"content_type":"html","html_draft":{"request","html","css"}} 를 그대로 받는 정화 대역. */
    public static function htmlColumn(string $html): array
    {
        return ['content_type' => 'html', 'html_draft' => ['request' => '블록', 'html' => $html, 'css' => '']];
    }

    public static function passThroughHtml(): HtmlBlockDraftInterface
    {
        return new class implements HtmlBlockDraftInterface {
            public function prompts(int $domainId, string $request, ?array $current = null): array
            {
                return ['system' => '', 'user' => '', 'schema' => []];
            }

            public function finalize(int $domainId, string $scopeKey, string $request, array $result, ?array $current = null): array
            {
                return ['html' => $result['html'], 'css' => $result['css'], 'notes' => '', 'audit' => [], 'warnings' => []];
            }
        };
    }

    /**
     * 설치된 스킨 대역 — 파일을 훑지 않고 타입마다 같은 목록을 돌려준다.
     *
     * @param list<string> $installed
     */
    public static function skins(array $installed): BlockSkinService
    {
        return new class ($installed) extends BlockSkinService {
            /** @param list<string> $installed */
            public function __construct(private readonly array $installed)
            {
            }

            public function getSkinList(string $contentType, bool $includeSuperOnly = false): array
            {
                return array_map(static fn (string $s): array => ['value' => $s, 'label' => $s], $this->installed);
            }
        };
    }

    /** 검증·미리보기·적용을 차례로 하고 변경 묶음 ID 를 돌려준다. @param list<array<string,mixed>> $operations */
    public function applied(int $domainId, array $operations, SiteEditActor $actor): string
    {
        $id = $this->engine->validate($domainId, self::plan($operations), $actor)['change_set_id'];
        $this->engine->preview($domainId, $id, $actor);
        $this->engine->apply($domainId, $id, $actor);
        return $id;
    }

    /** @param list<array<string,mixed>> $operations @return array<string,mixed> */
    public static function plan(array $operations): array
    {
        return ['schema_version' => 1, 'operations' => $operations];
    }

    /** @param array<string,mixed> $target @param array<string,mixed> $input @return array<string,mixed> */
    public static function op(string $id, string $tool, array $target, array $input = []): array
    {
        return ['op_id' => $id, 'tool' => $tool, 'target' => $target, 'input' => $input];
    }

    public static function assertRejected(string $code, callable $work): void
    {
        try {
            $work();
            Assert::fail("{$code} 로 거절되어야 합니다.");
        } catch (SiteEditorOperationRejectedException $e) {
            Assert::assertSame($code, $e->errorCode, $e->getMessage());
        }
    }
}
