<?php
declare(strict_types=1);

namespace Tests\Faq\Unit\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorSnapshotSectionInterface;
use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Entity\Domain\Domain;
use Mublo\Infrastructure\Database\Database;
use Mublo\Plugin\Faq\Repository\FaqRepository;
use Mublo\Plugin\Faq\Service\FaqService;
use Mublo\Plugin\Faq\SiteEditor\FaqPreviewOverlay;
use Mublo\Plugin\Faq\SiteEditor\FaqSiteEditHandler;
use Mublo\Plugin\Faq\SiteEditor\FaqSiteEditRestoreHandler;
use Mublo\Plugin\Faq\SiteEditor\FaqSiteEditSnapshot;
use Mublo\Service\Block\BlockColumnPayloadNormalizer;
use Mublo\Service\Block\BlockContentSanitizer;
use Mublo\Service\Block\BlockReadOverlay;
use Mublo\Service\Block\BlockSkinService;
use Mublo\Service\Board\BoardGroupReadOverlay;
use Mublo\Service\Board\BoardReadOverlay;
use Mublo\Service\Menu\MenuReadOverlay;
use Mublo\Service\Site\ThemeReadOverlay;
use Mublo\Service\SiteEditor\Planner\SiteEditPromptBuilder;
use Mublo\Service\SiteEditor\Preview\SitePreviewOverlayLoader;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditSqlite;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteMutationRecorder;

/** FAQ 플러그인이 ContractRegistry 로 더한 사이트 편집 도구를 실제 FaqService·SQLite 로 확인한다. */
final class FaqSiteEditTest extends TestCase
{
    private const DOMAIN = 7;

    private Database $db;
    private FaqRepository $repository;
    private FaqPreviewOverlay $overlay;
    private FaqService $faq;
    private ContractRegistry $registry;
    private SiteEditHarness $site;
    private SiteEditActor $operator;
    private int $shipping;
    private int $refund;

    protected function setUp(): void
    {
        $this->db = SiteEditSqlite::create();
        $this->db->execute('CREATE TABLE faq_categories (
            category_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, category_name TEXT NOT NULL,
            category_slug TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NULL, updated_at TEXT NULL, UNIQUE (domain_id, category_slug))');
        $this->db->execute('CREATE TABLE faq_items (
            faq_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, category_id INTEGER NOT NULL,
            question TEXT NOT NULL, answer TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NULL, updated_at TEXT NULL)');

        $this->repository = new FaqRepository($this->db);
        $this->overlay = new FaqPreviewOverlay($this->repository);
        $this->faq = new FaqService($this->repository, null, new SqliteMutationRecorder($this->db), $this->overlay);

        $this->registry = new ContractRegistry();
        $this->registry->register(SiteEditorOperationHandlerInterface::class, 'faq', fn () => new FaqSiteEditHandler($this->faq, $this->repository));
        $this->registry->register(SiteEditorResourceRestoreHandlerInterface::class, 'faq', fn () => new FaqSiteEditRestoreHandler($this->faq, $this->repository));
        $this->registry->register(SiteEditorSnapshotSectionInterface::class, 'faq', fn () => new FaqSiteEditSnapshot($this->repository));
        $this->registry->register(SiteEditorPreviewOverlayInterface::class, 'faq', fn () => $this->overlay);
        $this->site = new SiteEditHarness($this->registry, $this->db);
        $this->operator = SiteEditActor::admin(3, false);

        $this->shipping = (int) $this->faq->createCategory(self::DOMAIN, ['category_name' => '배송'])->get('category_id');
        $this->refund = (int) $this->faq->createCategory(self::DOMAIN, ['category_name' => '환불', 'sort_order' => 1])->get('category_id');
        $this->faq->createItem(self::DOMAIN, ['category_id' => $this->shipping, 'question' => '언제 오나요?', 'answer' => '<p>2~3일</p>']);
    }

    public function testCatalogListsFaqToolsAfterCoreToolsAndTheyAreAvailable(): void
    {
        $catalog = $this->site->engine->toolCatalog();
        $tools = $this->site->engine->availableTools(self::DOMAIN, SiteEditActor::api());

        $this->assertSame(['faq_category.add', 'faq_category.update', 'faq.add', 'faq.update'], array_slice(array_keys($catalog), -4));
        $this->assertSame('faq', $catalog['faq.add']['group']);
        foreach (FaqSiteEditHandler::TOOLS as $tool) {
            $this->assertArrayHasKey($tool, $tools);
        }

        $prompt = (new SiteEditPromptBuilder())->build(['tools' => $tools], 'FAQ 추가해줘', 'screen:main', $catalog);
        $this->assertStringContainsString('- faq.add target {category: 분류ID}', $prompt['system']);
        $enum = $prompt['schema']['properties']['operations']['items']['properties']['tool']['enum'];
        $this->assertContains('faq_category.add', $enum);
    }

    public function testAdminSavesAreRecordedInSiteHistory(): void
    {
        $revisions = (new SqliteMutationRecorder($this->db))->resourceRevisions(self::DOMAIN, [
            'faq_category:' . $this->shipping, 'faq_category:' . $this->refund, 'faq_item:1',
        ]);
        $this->assertSame([1, 1, 1], array_column($revisions, 'revision'));

        $this->faq->updateItem(self::DOMAIN, 1, ['category_id' => $this->shipping, 'question' => '언제 오나요?', 'answer' => '<p>2일</p>']);
        $this->assertSame(2, (new SqliteMutationRecorder($this->db))->resourceRevisions(self::DOMAIN, ['faq_item:1'])['faq_item:1']['revision']);
    }

    public function testAddCategoryWithQuestionsThenUpdateAndRestoreEverything(): void
    {
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'faq_category.add', [], ['category_name' => '회원', 'sort_order' => 2]),
            SiteEditHarness::op('op_02', 'faq.add', ['category' => ['$ref' => 'op_01.result.category_id']], [
                'question' => '탈퇴는 어떻게 하나요?', 'answer' => "마이페이지에서 합니다.\n바로 처리됩니다.\n\n복구는 안 됩니다.",
            ]),
            SiteEditHarness::op('op_03', 'faq.update', ['faq' => 1], ['question' => '배송은 얼마나 걸리나요?', 'is_active' => false]),
            SiteEditHarness::op('op_04', 'faq_category.update', ['category' => $this->refund], ['category_name' => '환불·교환']),
        ]), $this->operator)['change_set_id'];

        $preview = $this->site->engine->preview(self::DOMAIN, $id, $this->operator);
        $this->assertNull($this->repository->findCategoryBySlug(self::DOMAIN, $preview['results']['op_01']['category_slug']), '미리보기는 롤백된다');

        $applied = $this->site->engine->apply(self::DOMAIN, $id, $this->operator);
        $member = $this->repository->findCategory($applied['results']['op_01']['category_id'], self::DOMAIN);
        $this->assertSame(['회원', 2], [$member['category_name'], (int) $member['sort_order']]);
        $added = $this->repository->findItem($applied['results']['op_02']['faq_id'], self::DOMAIN);
        $this->assertSame('<p>마이페이지에서 합니다.<br>' . "\n" . '바로 처리됩니다.</p><p>복구는 안 됩니다.</p>', $added['answer'], '태그 없는 글은 문단·줄바꿈으로');
        $updated = $this->repository->findItem(1, self::DOMAIN);
        $this->assertSame(['배송은 얼마나 걸리나요?', '<p>2~3일</p>', 0], [$updated['question'], $updated['answer'], (int) $updated['is_active']], '주지 않은 값은 그대로');
        $this->assertSame('환불·교환', $this->repository->findCategory($this->refund, self::DOMAIN)['category_name']);

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);

        $this->assertNull($this->repository->findCategory($member['category_id'], self::DOMAIN), '항목을 먼저 지운 뒤 만든 분류를 지운다');
        $this->assertNull($this->repository->findItem($added['faq_id'], self::DOMAIN));
        $restored = $this->repository->findItem(1, self::DOMAIN);
        $this->assertSame(['언제 오나요?', 1], [$restored['question'], (int) $restored['is_active']]);
        $this->assertSame('환불', $this->repository->findCategory($this->refund, self::DOMAIN)['category_name']);
    }

    public function testAnswerHtmlIsSanitizedWithWarnings(): void
    {
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'faq.add', ['category' => $this->shipping], [
                'question' => '지도는요?',
                'answer' => '<p onclick="x()">여기<script>alert(1)</script></p><iframe src="https://evil.test"></iframe>'
                    . '<img src="https://evil.test/a.png"><img src="/storage/a.png"><ul><li><strong>본점</strong></li></ul>',
            ]),
        ]), $this->operator)['change_set_id'];
        $this->site->engine->preview(self::DOMAIN, $id, $this->operator);
        $applied = $this->site->engine->apply(self::DOMAIN, $id, $this->operator);

        $answer = $this->repository->findItem($applied['results']['op_01']['faq_id'], self::DOMAIN)['answer'];
        foreach (['onclick', '<script', 'alert', 'iframe', 'evil.test'] as $gone) {
            $this->assertStringNotContainsString($gone, $answer);
        }
        $this->assertStringContainsString('/storage/a.png', $answer);
        $this->assertStringContainsString('<strong>본점</strong>', $answer);
        $this->assertNotEmpty($applied['warnings'], '정화하면 경고로 알린다');
    }

    public function testTextWithOnlyAStrayTagStillBecomesParagraphs(): void
    {
        $applied = $this->site->engine->apply(self::DOMAIN, $this->previewed([
            SiteEditHarness::op('op_01', 'faq.add', ['category' => $this->shipping], ['question' => '반품?', 'answer' => "첫 줄 & 둘\n둘째 줄<script>x()</script>"]),
        ]), $this->operator);

        $this->assertSame('<p>첫 줄 &amp; 둘<br>' . "\n" . '둘째 줄</p>', $this->repository->findItem($applied['results']['op_01']['faq_id'], self::DOMAIN)['answer']);
        $this->assertNotEmpty($applied['warnings']);
    }

    /** @param list<array<string,mixed>> $operations */
    private function previewed(array $operations): string
    {
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan($operations), $this->operator)['change_set_id'];
        $this->site->engine->preview(self::DOMAIN, $id, $this->operator);
        return $id;
    }

    public function testRejectsBadInput(): void
    {
        $validate = fn (array $op) => fn () => $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([$op]), $this->operator);

        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate(SiteEditHarness::op('op_01', 'faq_category.add', [], ['category_name' => '<b>굵게</b>'])));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate(SiteEditHarness::op('op_01', 'faq.add', ['category' => $this->shipping], ['question' => '질문'])));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate(SiteEditHarness::op('op_01', 'faq.add', ['category' => $this->shipping], ['question' => '질문', 'answer' => '<script>x</script>'])));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate(SiteEditHarness::op('op_01', 'faq.update', ['faq' => 1], ['faq_id' => 2])));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, $validate(SiteEditHarness::op('op_01', 'faq.update', ['faq' => 1], [])));
        SiteEditHarness::assertRejected(SiteEditErrorCode::TARGET_NOT_FOUND, $validate(SiteEditHarness::op('op_01', 'faq.update', ['faq' => 999], ['question' => '질문'])));
        SiteEditHarness::assertRejected(SiteEditErrorCode::TARGET_NOT_FOUND, $validate(SiteEditHarness::op('op_01', 'faq.update', ['faq' => 1], ['category_id' => 999])));
    }

    public function testRestoreRefusesToDropCategoryThatGainedQuestionsLater(): void
    {
        $id = $this->site->applied(self::DOMAIN, [
            SiteEditHarness::op('op_01', 'faq_category.add', [], ['category_name' => '회원']),
        ], $this->operator);
        $categoryId = (int) array_column($this->repository->findCategories(self::DOMAIN), 'category_id', 'category_name')['회원'];
        $this->faq->createItem(self::DOMAIN, ['category_id' => $categoryId, 'question' => '나중 질문', 'answer' => '<p>답</p>']);

        SiteEditHarness::assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->site->engine->restore(self::DOMAIN, $id, $this->operator));
        $this->assertNotNull($this->repository->findCategory($categoryId, self::DOMAIN));
    }

    public function testSnapshotSectionSummarisesFaq(): void
    {
        $this->faq->createItem(self::DOMAIN, ['category_id' => $this->refund, 'question' => '긴 답', 'answer' => '<p>' . str_repeat('가', 120) . '</p>']);

        $faq = (new FaqSiteEditSnapshot($this->repository))->snapshot(self::DOMAIN);

        $this->assertSame('/faq', $faq['url']);
        $this->assertSame(['배송', '환불'], array_column($faq['categories'], 'category_name'));
        $this->assertSame('2~3일', $faq['categories'][0]['items'][0]['answer_preview']);
        $this->assertSame(81, mb_strlen($faq['categories'][1]['items'][0]['answer_preview']), '답변은 앞부분만');
    }

    public function testPreviewOverlayShowsDraftCategoryAndQuestionsThroughFaqService(): void
    {
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'faq_category.add', [], ['category_name' => '회원', 'sort_order' => 0]),
            SiteEditHarness::op('op_02', 'faq.add', ['category' => ['$ref' => 'op_01.result.category_id']], ['question' => '탈퇴?', 'answer' => '마이페이지']),
            SiteEditHarness::op('op_03', 'faq.update', ['faq' => 1], ['is_active' => false]),
        ]), $this->operator)['change_set_id'];
        $token = $this->site->engine->preview(self::DOMAIN, $id, $this->operator)['preview_token'];
        $state = $this->site->engine->previewState(self::DOMAIN, $token)['state'];

        $loader = new SitePreviewOverlayLoader(
            new BlockReadOverlay(new BlockColumnPayloadNormalizer(new BlockContentSanitizer(), new BlockSkinService())),
            new MenuReadOverlay(),
            new ThemeReadOverlay(),
            new BoardReadOverlay(),
            new BoardGroupReadOverlay(),
            $this->site->blocks,
            $this->site->menus,
            $this->registry,
            static function (): void {
            }
        );
        $context = new Context(new Request('GET', '/faq'));
        $context->setDomainInfo(Domain::fromArray(['domain_id' => self::DOMAIN, 'domain' => 'example.test']));

        $this->assertSame([], $loader->load(self::DOMAIN, $state, $context));

        $categories = $this->faq->getCategories(self::DOMAIN);
        $this->assertSame(['배송', '회원', '환불'], array_column($categories, 'category_name'), '새 분류는 같은 순서값에서 뒤에');
        $this->assertSame([0, 1, 0], array_map('intval', array_column($categories, 'item_count')), '숨긴 질문은 세지 않는다');
        $this->assertLessThan(0, (int) $categories[1]['category_id']);
        $grouped = $this->faq->getGroupedAll(self::DOMAIN);
        $this->assertSame(['탈퇴?'], array_column(array_merge(...array_column($grouped, 'items')), 'question'));
        $this->assertCount(2, $this->repository->findCategories(self::DOMAIN), '저장소는 그대로');

        $loader->clear();
        $this->assertSame(['배송', '환불'], array_column($this->faq->getCategories(self::DOMAIN), 'category_name'));
    }
}
