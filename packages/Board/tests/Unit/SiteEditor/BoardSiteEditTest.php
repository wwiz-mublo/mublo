<?php
declare(strict_types=1);

namespace Tests\Board\Unit\SiteEditor;

use Mublo\Contract\Board\BoardGroupQueryInterface;
use Mublo\Contract\Board\BoardManagementInterface;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Entity\Domain\Domain;
use Mublo\Service\Block\BlockColumnPayloadNormalizer;
use Mublo\Service\Block\BlockContentSanitizer;
use Mublo\Service\Block\BlockReadOverlay;
use Mublo\Service\Block\BlockSkinService;
use Mublo\Service\Board\BoardGroupReadOverlay;
use Mublo\Service\Board\BoardReadOverlay;
use Mublo\Service\Menu\MenuReadOverlay;
use Mublo\Service\Site\ThemeReadOverlay;
use Mublo\Service\SiteEditor\Preview\SitePreviewOverlayLoader;
use Mublo\Packages\Board\SiteEditor\BoardSiteEditHandler;
use Mublo\Packages\Board\SiteEditor\BoardSiteEditRestoreHandler;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditSqlite;

/** Board 가 ContractRegistry 로 더한 게시판 도구를 엔진과 실제 트랜잭션(SQLite)으로 확인한다. */
final class BoardSiteEditTest extends TestCase
{
    private const DOMAIN = 7;

    private SqliteBoardStore $boards;
    private SiteEditHarness $site;
    private SiteEditActor $operator;
    private int $communityGroup;
    private int $notice;

    protected function setUp(): void
    {
        $db = SiteEditSqlite::create();
        $this->boards = new SqliteBoardStore($db);
        $registry = new ContractRegistry();
        $registry->register(SiteEditorOperationHandlerInterface::class, 'board', fn () => new BoardSiteEditHandler($this->boards, $this->boards, $this->boards, ['basic', 'gallery']));
        $registry->register(SiteEditorResourceRestoreHandlerInterface::class, 'board', fn () => new BoardSiteEditRestoreHandler($this->boards, $this->boards, $this->boards));
        $this->site = new SiteEditHarness($registry, $db);
        $this->operator = SiteEditActor::admin(3, false);

        $this->communityGroup = (int) $this->boards->ensureGroup(self::DOMAIN, 'community', ['group_name' => '커뮤니티'])->get('group_id');
        $this->notice = (int) $this->boards->ensureBoard(self::DOMAIN, 'notice', ['group_slug' => 'community', 'board_name' => '공지사항', 'placeholder_posts' => []])->get('board_id');
    }

    public function testAvailableToolsOfferSkinsAndGroupsToChooseFrom(): void
    {
        $tools = $this->site->engine->availableTools(self::DOMAIN, SiteEditActor::api());

        $this->assertSame([], $tools['board_group.add']);
        $this->assertSame(['basic', 'gallery'], array_column($tools['board.add']['board_skin'], 'value'));
        $this->assertSame(
            [['value' => (string) $this->communityGroup, 'label' => '커뮤니티', 'description' => 'community']],
            $tools['board.update']['group']
        );
    }

    public function testAddGroupAndBoardThenUpdateAndRestoreEverything(): void
    {
        $noticeBefore = $this->boards->getBoard(self::DOMAIN, $this->notice)?->values;

        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'board_group.add', [], ['group_slug' => 'gallery', 'group_name' => '갤러리']),
            SiteEditHarness::op('op_02', 'board.add', ['group' => ['$ref' => 'op_01.result.group_id']], [
                'board_slug' => 'photos', 'board_name' => '사진', 'board_skin' => 'gallery', 'write_level' => 2,
            ]),
            SiteEditHarness::op('op_03', 'board.update', ['board' => $this->notice], [
                'board_name' => '알림', 'group_id' => ['$ref' => 'op_01.result.group_id'], 'use_comment' => false,
            ]),
        ]), $this->operator)['change_set_id'];

        $preview = $this->site->engine->preview(self::DOMAIN, $id, $this->operator);
        $this->assertNull($this->boards->findBoardBySlug(self::DOMAIN, 'photos'), '미리보기는 롤백된다');
        $state = $this->site->engine->previewState(self::DOMAIN, $preview['preview_token'])['state']['resources'];
        $this->assertSame('알림', $state['board:' . $this->notice]['after']['values']['board_name']);
        $this->assertSame('/board/photos', $preview['results']['op_02']['url']);

        $applied = $this->site->engine->apply(self::DOMAIN, $id, $this->operator);
        $photos = $this->boards->findBoardBySlug(self::DOMAIN, 'photos');
        $gallery = $this->boards->findGroupBySlug(self::DOMAIN, 'gallery');
        $this->assertNotNull($photos);
        $this->assertNotNull($gallery);
        $this->assertSame([$gallery->groupId, 'gallery', 2, 0], [$photos->groupId, $photos->values['board_skin'], $photos->values['write_level'], $photos->articleCount], '편집기로 만든 게시판에는 첫 글이 없다');
        $this->assertSame($photos->boardId, $applied['results']['op_02']['board_id']);
        $notice = $this->boards->getBoard(self::DOMAIN, $this->notice);
        $this->assertSame(['알림', $gallery->groupId, false], [$notice?->name, $notice?->groupId, $notice?->values['use_comment']]);

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);

        $this->assertNull($this->boards->findBoardBySlug(self::DOMAIN, 'photos'));
        $this->assertNull($this->boards->findGroupBySlug(self::DOMAIN, 'gallery'), '게시판을 먼저 되돌린 뒤 빈 그룹을 지운다');
        $this->assertEquals($noticeBefore, $this->boards->getBoard(self::DOMAIN, $this->notice)?->values);
    }

    public function testPreviewShowsNewGroupAndBoardWithDraftIds(): void
    {
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'board_group.add', [], ['group_slug' => 'gallery', 'group_name' => '갤러리']),
            SiteEditHarness::op('op_02', 'board.add', ['group' => ['$ref' => 'op_01.result.group_id']], ['board_slug' => 'photos', 'board_name' => '사진']),
            SiteEditHarness::op('op_03', 'board.update', ['board' => $this->notice], ['board_name' => '알림']),
        ]), $this->operator)['change_set_id'];
        $token = $this->site->engine->preview(self::DOMAIN, $id, $this->operator)['preview_token'];
        $state = $this->site->engine->previewState(self::DOMAIN, $token)['state'];

        $contracts = new ContractRegistry();
        $contracts->bind(BoardManagementInterface::class, $this->boards);
        $contracts->bind(BoardGroupQueryInterface::class, $this->boards);
        $boards = new BoardReadOverlay();
        $groups = new BoardGroupReadOverlay();
        $loader = new SitePreviewOverlayLoader(
            new BlockReadOverlay(new BlockColumnPayloadNormalizer(new BlockContentSanitizer(), new BlockSkinService())),
            new MenuReadOverlay(),
            new ThemeReadOverlay(),
            $boards,
            $groups,
            $this->site->blocks,
            $this->site->menus,
            $contracts,
            static function (): void {
            }
        );
        $context = new Context(new Request('GET', '/board/photos'));
        $context->setDomainInfo(Domain::fromArray(['domain_id' => self::DOMAIN, 'domain' => 'example.test']));

        $this->assertSame([], $loader->load(self::DOMAIN, $state, $context));

        $gallery = $groups->findBySlug(self::DOMAIN, 'gallery');
        $photos = $boards->findBySlug(self::DOMAIN, 'photos');
        $this->assertNotNull($gallery);
        $this->assertNotNull($photos);
        $this->assertLessThan(0, $gallery->groupId, '새 그룹은 음수 임시 ID');
        $this->assertLessThan(0, $photos->boardId, '새 게시판은 음수 임시 ID');
        $this->assertSame($gallery->groupId, $photos->groupId, '새 게시판은 새 그룹의 임시 ID 를 가리킨다');
        $this->assertSame('알림', $boards->findById($this->notice)?->name);
        $this->assertNotNull($groups->findBySlug(self::DOMAIN, 'community'), '바뀌지 않은 그룹도 목록에 있다');
    }

    public function testRestoreKeepsABoardThatGotPosts(): void
    {
        $id = $this->site->applied(self::DOMAIN, [
            SiteEditHarness::op('op_01', 'board.add', ['group' => $this->communityGroup], ['board_slug' => 'qna', 'board_name' => '묻고 답하기']),
        ], $this->operator);
        $qna = $this->boards->findBoardBySlug(self::DOMAIN, 'qna');
        $this->assertNotNull($qna);
        $this->boards->addArticle($qna->boardId);

        SiteEditHarness::assertRejected(
            SiteEditErrorCode::RESTORE_RESOURCE_CHANGED,
            fn () => $this->site->engine->restore(self::DOMAIN, $id, $this->operator)
        );
        $this->assertNotNull($this->boards->findBoardBySlug(self::DOMAIN, 'qna'));
    }

    public function testRestoreIsRejectedWhenTheBoardWasEditedAfterApply(): void
    {
        $id = $this->site->applied(self::DOMAIN, [
            SiteEditHarness::op('op_01', 'board.update', ['board' => $this->notice], ['per_page' => 10]),
        ], $this->operator);
        $this->site->db->transaction(function (): void {
            $context = SiteMutationContext::create(self::DOMAIN, SiteMutationContext::SOURCE_ADMIN);
            $this->boards->updateBoard(self::DOMAIN, $this->notice, ['board_name' => '운영자 수정'], $context);
            $this->site->recorder->record($context);
        });

        SiteEditHarness::assertRejected(
            SiteEditErrorCode::RESTORE_RESOURCE_CHANGED,
            fn () => $this->site->engine->restore(self::DOMAIN, $id, $this->operator)
        );
    }

    public function testInvalidBoardOperationsAreRejectedAtValidation(): void
    {
        $reject = fn (string $code, string $tool, array $target, array $input) => SiteEditHarness::assertRejected(
            $code,
            fn () => $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([SiteEditHarness::op('op_01', $tool, $target, $input)]), $this->operator)
        );

        $reject(SiteEditErrorCode::OPERATION_INVALID, 'board.add', ['group' => $this->communityGroup], ['board_slug' => 'notice', 'board_name' => '중복']);
        $reject(SiteEditErrorCode::OPERATION_INVALID, 'board.add', ['group' => $this->communityGroup], ['board_slug' => 'Bad Slug', 'board_name' => 'x']);
        $reject(SiteEditErrorCode::TARGET_NOT_FOUND, 'board.add', ['group' => 999], ['board_slug' => 'free', 'board_name' => '자유']);
        $reject(SiteEditErrorCode::OPERATION_INVALID, 'board.update', ['board' => $this->notice], ['is_secret_board' => true]);
        $reject(SiteEditErrorCode::OPERATION_INVALID, 'board.update', ['board' => $this->notice], ['board_skin' => 'no-such-skin']);
        $reject(SiteEditErrorCode::OPERATION_INVALID, 'board.update', ['board' => $this->notice], ['write_level' => '0']);
        $reject(SiteEditErrorCode::TARGET_NOT_FOUND, 'board.update', ['board' => 999], ['board_name' => 'x']);
        $reject(SiteEditErrorCode::OPERATION_INVALID, 'board_group.add', [], ['group_slug' => 'community', 'group_name' => '중복']);
    }
}
