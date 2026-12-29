<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Planner;

use Mublo\Contract\AI\AiGatewayInterface;
use Mublo\Contract\AI\AiRequest;
use Mublo\Contract\AI\AiResponse;
use Mublo\Contract\Block\BlockPageQueryInterface;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Entity\Block\BlockPage;
use Mublo\Service\AI\AiAssetService;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\Planner\SiteEditPlanner;
use Mublo\Service\SiteEditor\Planner\SiteEditPromptBuilder;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteSnapshotBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteFrameStore;

/** 웹 AI 입력창 — 스냅샷 축약·응답 스키마, AI 응답 → 엔진 검증·미리보기. */
final class SiteEditPlannerTest extends TestCase
{
    private const DOMAIN = 7;

    private SiteEditHarness $site;
    private SiteEditActor $operator;
    /** @var list<array<string,mixed>> AI 가 돌려줄 응답(차례로) */
    private array $answers = [];
    /** @var list<AiRequest> */
    private array $requests = [];
    private bool $aiReady = true;
    private int $mainRow;
    private string $community;

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
        $this->operator = SiteEditActor::admin(3, false);
        $this->site->settings->seed(self::DOMAIN, 'site', ['site_title' => '옛 이름']);
        $this->site->settings->seed(self::DOMAIN, 'theme', ['frame' => 'basic']);
        $this->mainRow = $this->site->blocks->seed(self::DOMAIN, ['position' => 'contenthead', 'menu' => '__index__'], '메인 소개');
        $this->community = $this->site->menus->seed(self::DOMAIN, '커뮤니티')['menu_code'];
        $this->site->blocks->seed(self::DOMAIN, ['position' => 'contenthead', 'menu' => $this->community], '커뮤니티 전용');
        $this->site->blocks->seed(self::DOMAIN, ['position' => 'topbar'], '전역 공지');
    }

    public function testPlanIsValidatedAndPreviewedWithoutTouchingTheSite(): void
    {
        $this->answers[] = $this->answer([
            ['op_id' => 'op_01', 'tool' => 'site.update', 'note' => '사이트 이름 변경', 'target_json' => '{}', 'input_json' => '{"site_title":"새 이름"}'],
            ['op_id' => 'op_02', 'tool' => 'block.toggle', 'note' => '소개 숨김', 'target_json' => '{"row":' . $this->mainRow . '}', 'input_json' => '{"active":false}'],
        ]);

        $result = $this->planner()->plan(self::DOMAIN, $this->operator, '이름 바꾸고 소개 숨겨줘', 'screen:main');

        $this->assertNotNull($result['change_set_id']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $result['preview_token']);
        $this->assertSame(['사이트 이름 변경', '소개 숨김'], array_column($result['operations'], 'note'));
        $this->assertSame('previewed', $this->site->engine->changeSet(self::DOMAIN, $result['change_set_id'])['status']);
        $this->assertSame('옛 이름', $this->site->settings->getSiteConfig(self::DOMAIN)['site_title'], '적용 전에는 사이트가 그대로입니다.');
        $this->assertSame('admin', $this->site->engine->changeSet(self::DOMAIN, $result['change_set_id'])['source']);
    }

    public function testPromptFocusesOnTheEditingScreenAndFitsTheGatewayLimit(): void
    {
        $this->answers[] = $this->answer([]);
        $this->planner()->plan(self::DOMAIN, $this->operator, '정리해줘', 'screen:main');
        $user = $this->requests[0]->getUserPrompt();

        $this->assertStringContainsString('메인 소개', $user);
        $this->assertStringContainsString('전역 공지', $user, '전역 자리는 모든 화면에 보입니다.');
        $this->assertStringNotContainsString('커뮤니티 전용', $user, '다른 메뉴 화면의 행은 싣지 않습니다.');
        $this->assertLessThanOrEqual(SiteEditPromptBuilder::PROMPT_BUDGET, mb_strlen($this->requests[0]->getSystemPrompt() . $user));

        $this->answers[] = $this->answer([]);
        $this->planner()->plan(self::DOMAIN, $this->operator, '정리해줘', 'menu:' . $this->community);
        $this->assertStringContainsString('커뮤니티 전용', $this->requests[1]->getUserPrompt());
        $this->assertStringNotContainsString('메인 소개', $this->requests[1]->getUserPrompt());
    }

    public function testLargeHtmlIsTruncatedAndMarkedSoTheAiDoesNotRewriteIt(): void
    {
        $big = '<section>' . str_repeat('<p>긴 문단입니다.</p>', 1500) . '</section>';
        $this->site->blocks->seed(self::DOMAIN, ['position' => 'index', 'menu' => '__index__'], '큰 블록', [
            ['content_type' => 'html', 'content_config' => ['html' => $big, 'css' => '']],
        ]);
        $this->answers[] = $this->answer([]);

        $this->planner()->plan(self::DOMAIN, $this->operator, '정리해줘', 'screen:main');

        $prompt = $this->requests[0];
        $this->assertStringContainsString('"html_truncated":true', $prompt->getUserPrompt());
        $this->assertLessThanOrEqual(SiteEditPromptBuilder::PROMPT_BUDGET, mb_strlen($prompt->getSystemPrompt() . $prompt->getUserPrompt()));
    }

    public function testResponseSchemaIsStrictAndListsOnlyAvailableTools(): void
    {
        $this->answers[] = $this->answer([]);
        $this->planner()->plan(self::DOMAIN, $this->operator, '정리해줘', '');
        $schema = $this->requests[0]->getResponseSchema();

        $item = $schema['properties']['operations']['items'];
        foreach ([$schema, $item] as $object) {
            $this->assertFalse($object['additionalProperties']);
            $this->assertSame(array_keys($object['properties']), $object['required'], '엄격 모드는 모든 키를 required 로 요구합니다.');
        }
        $this->assertContains('block.add', $item['properties']['tool']['enum']);
        $this->assertNotContains('board.add', $item['properties']['tool']['enum'], 'Board 가 없으면 게시판 도구도 없습니다.');
    }

    public function testNoOperationsMeansNoChangeSet(): void
    {
        $this->answers[] = $this->answer([], '이미 원하시는 상태입니다.');

        $result = $this->planner()->plan(self::DOMAIN, $this->operator, '그대로 둬', 'screen:main');

        $this->assertNull($result['change_set_id']);
        $this->assertSame('이미 원하시는 상태입니다.', $result['reply']);
        $this->assertSame([], $this->site->engine->history(self::DOMAIN));
    }

    public function testUnreadableOrRejectedPlansAreNotRetried(): void
    {
        $this->answers[] = $this->answer([['op_id' => 'op_01', 'tool' => 'site.update', 'note' => '', 'target_json' => '{}', 'input_json' => '{site_title:']]);
        SiteEditHarness::assertRejected(SiteEditErrorCode::PLAN_SCHEMA_INVALID, fn () => $this->planner()->plan(self::DOMAIN, $this->operator, '이름', ''));

        $this->answers[] = $this->answer([['op_id' => 'op_01', 'tool' => 'block.toggle', 'note' => '', 'target_json' => '{"row":999}', 'input_json' => '{"active":false}']]);
        SiteEditHarness::assertRejected(SiteEditErrorCode::TARGET_NOT_FOUND, fn () => $this->planner()->plan(self::DOMAIN, $this->operator, '숨겨', ''));

        $this->assertCount(2, $this->requests, '거절돼도 AI 를 다시 부르지 않습니다(운영자 토큰).');
    }

    public function testWithoutAiSettingsNothingIsCalled(): void
    {
        $this->aiReady = false;

        try {
            $this->planner()->plan(self::DOMAIN, $this->operator, '이름', '');
            $this->fail('AI 설정이 없으면 거절해야 합니다.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('AI 설정', $e->getMessage());
        }
        $this->assertSame([], $this->requests);
        $this->assertFalse($this->planner()->isAvailable(self::DOMAIN));
    }

    public function testRequestLengthIsLimited(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->planner()->plan(self::DOMAIN, $this->operator, str_repeat('가', SiteEditPromptBuilder::MAX_REQUEST_LENGTH + 1), '');
    }

    /** 표시 키 목록은 타입마다 되풀이되므로 묶음 이름으로, 긴 후보 목록은 잘라 프롬프트에 싣는다. */
    public function testContentTypesAreCompactedForThePrompt(): void
    {
        $snapshot = [
            'tools' => [],
            'content_types' => [
                ['content_type' => 'board', 'editable' => true, 'display' => ['pc_count', 'mo_count', 'aos', 'aos_duration'],
                 'items' => ['mode' => 'list', 'candidates' => array_map(static fn (int $i): array => ['id' => "b{$i}", 'label' => "게시판{$i}"], range(1, 40))]],
                ['content_type' => 'survey', 'editable' => false],
            ],
            'display_fields' => \Mublo\Core\Block\BlockDisplayOptions::describe(['count' => true, 'style' => true, 'aos' => true]),
        ];

        $user = (new SiteEditPromptBuilder())->build($snapshot, '최신글 넣어줘', 'screen:main')['user'];
        $data = json_decode(substr($user, (int) strpos($user, '{')), true);

        self::assertSame(['count', 'aos'], $data['content_types'][0]['display']);
        self::assertCount(30, $data['content_types'][0]['items']['candidates']);
        self::assertTrue($data['content_types'][0]['items']['more']);
        self::assertCount(1, $data['content_types'], '고칠 수 없는 타입은 싣지 않는다');
        self::assertSame(['count', 'style', 'aos'], array_keys($data['display_fields']));
        self::assertArrayHasKey('pc_style', $data['display_fields']['style']);
    }

    public function testPromptBudgetFitsInsideTheAiGatewayLimit(): void
    {
        self::assertLessThan(\Mublo\Service\AI\CoreAiGateway::MAX_PROMPT_CHARS, SiteEditPromptBuilder::PROMPT_BUDGET);
    }

    public function testExtensionSectionsAreCappedAndMarkedTruncated(): void
    {
        $categories = array_map(static fn (int $c): array => [
            'category_id' => $c,
            'items' => array_map(static fn (int $i): array => ['faq_id' => $c * 100 + $i], range(1, 30)),
        ], range(1, 70));
        $snapshot = ['tools' => [], 'extensions' => ['faq' => ['url' => '/faq', 'categories' => $categories], 'popup' => ['popups' => [['popup_id' => 1]]]]];

        $user = (new SiteEditPromptBuilder())->build($snapshot, 'FAQ 정리해줘', 'screen:main')['user'];
        $data = json_decode(substr($user, (int) strpos($user, '{')), true);

        $faq = $data['extensions']['faq'];
        self::assertTrue($faq['truncated']);
        self::assertCount(60, $faq['categories'], '목록 하나는 60개까지');
        $entries = count($faq['categories']) + array_sum(array_map(static fn (array $c): int => count($c['items']), $faq['categories']));
        self::assertLessThanOrEqual(120, $entries, '한 확장의 항목은 모두 합쳐 120개까지');
        self::assertSame(['popups' => [['popup_id' => 1]]], $data['extensions']['popup'], '작은 요약은 그대로');
    }

    public function testImageAssetsAreListedByIdAndSizeOnly(): void
    {
        $assets = array_map(static fn (int $i): array => [
            'asset_id' => $i, 'title' => "사진{$i}", 'name' => "p{$i}.png", 'mime_type' => 'image/png',
            'width' => 100, 'height' => 50, 'size' => 1234, 'created_at' => '2026-12-29 10:00:00',
        ], range(1, 30));
        $snapshot = ['tools' => [], 'site' => ['images' => ['logo_pc' => '/storage/D7/site/logo.png', 'favicon' => null]], 'assets' => $assets];

        $prompt = (new SiteEditPromptBuilder())->build($snapshot, '로고 바꿔줘', 'screen:main');
        $data = json_decode(substr($prompt['user'], (int) strpos($prompt['user'], '{')), true);

        self::assertCount(20, $data['assets'], '최근 20개까지');
        self::assertSame(['asset_id' => 1, 'title' => '사진1', 'width' => 100, 'height' => 50], $data['assets'][0]);
        self::assertSame('/storage/D7/site/logo.png', $data['site']['images']['logo_pc']);
        self::assertStringContainsString('selected_assets·assets 에 있는 asset_id 로만', $prompt['system']);
        self::assertSame([], $data['selected_assets']);

        $snapshot['selected_assets'] = [$assets[1]];
        $user = (new SiteEditPromptBuilder())->build($snapshot, '이걸로 로고 바꿔줘', 'screen:main')['user'];
        $data = json_decode(substr($user, (int) strpos($user, '{')), true);
        self::assertSame([2], array_column($data['selected_assets'], 'asset_id'));
        self::assertNotContains(2, array_column($data['assets'], 'asset_id'), '고른 이미지는 목록에 두 번 싣지 않습니다');
    }

    public function testPickedImagesAreSentAsMetadataAndMustExist(): void
    {
        $image = static fn (int $id, string $title): array => [
            'asset_id' => $id, 'title' => $title, 'name' => $title . '.png', 'mime_type' => 'image/png',
            'width' => 512, 'height' => 512, 'size' => 1000, 'created_at' => null,
        ];
        $assets = $this->createMock(AiAssetService::class);
        $assets->method('findImages')->willReturnCallback(static fn (int $domainId, array $ids): array => array_values(array_filter(
            [$image(12, '새 로고'), $image(13, '아이콘')],
            static fn (array $a): bool => $domainId === self::DOMAIN && in_array($a['asset_id'], $ids, true)
        )));
        $this->answers[] = $this->answer([]);

        $this->planner($assets)->plan(self::DOMAIN, $this->operator, '이걸로 로고 바꿔줘', 'screen:main', [12]);

        $user = $this->requests[0]->getUserPrompt();
        $data = json_decode(substr($user, (int) strpos($user, '{')), true);
        $this->assertSame([['asset_id' => 12, 'title' => '새 로고', 'width' => 512, 'height' => 512]], $data['selected_assets']);
        $this->assertStringContainsString('selected_assets 는 운영자가 이번 요청에 고른 이미지다', $this->requests[0]->getSystemPrompt());

        foreach ([[12, 99], [1, 2, 3, 4, 5, 6]] as $ids) {
            try {
                $this->planner($assets)->plan(self::DOMAIN, $this->operator, '로고', 'screen:main', $ids);
                $this->fail('거절되어야 합니다.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertCount(1, $this->requests, '고른 이미지가 맞지 않으면 AI 를 부르지 않습니다.');
    }

    public function testOnlyTheViewedPageCarriesItsSettings(): void
    {
        $page = static fn (int $id, string $code): array => [
            'slot' => ['page_id' => $id], 'page_code' => $code, 'title' => $code, 'is_active' => true,
            'settings' => ['page_title' => $code, 'layout_type' => 1], 'rows' => [],
        ];
        $snapshot = ['tools' => [], 'blocks' => ['positions' => [], 'slots' => [], 'pages' => [$page(12, 'about'), $page(13, 'event')]]];

        $user = (new SiteEditPromptBuilder())->build($snapshot, '제목 바꿔줘', 'page:12')['user'];
        $data = json_decode(substr($user, (int) strpos($user, '{')), true);

        self::assertSame(['page_title' => 'about', 'layout_type' => 1], $data['block_pages'][0]['settings']);
        self::assertArrayNotHasKey('settings', $data['block_pages'][1]);
    }

    public function testFocusIdsMapToScreens(): void
    {
        $this->assertSame(['label' => '메인 화면', 'menu' => '__index__', 'page_id' => null], SiteEditPromptBuilder::focus('screen:main'));
        $this->assertSame('community', SiteEditPromptBuilder::focus('menu:community')['menu']);
        $this->assertSame(12, SiteEditPromptBuilder::focus('page:12')['page_id']);
        $this->assertSame('__index__', SiteEditPromptBuilder::focus('menu:../../x')['menu'], '모르는 값은 메인 화면으로 봅니다.');
    }

    /**
     * @param list<array<string,string>> $operations
     * @return array<string,mixed>
     */
    public function testHeaderModeSendsOnlyTheHeaderWithTokensAndPreviewsTheUpdate(): void
    {
        $this->site->frames->saveDraft(self::DOMAIN, 'header', '<header class="mublo-header">운영 헤더</header>', '.mublo-header{}');
        $this->site->frames->publish(self::DOMAIN, 'header');
        $html = '<header class="mublo-header">새 헤더</header>';
        $this->answers[] = $this->answer([[
            'op_id' => 'op_01', 'tool' => 'frame.update', 'note' => '헤더 문구', 'target_json' => '{"part":"header"}',
            'input_json' => json_encode(['html_draft' => ['request' => '문구', 'html' => $html, 'css' => '']], JSON_UNESCAPED_UNICODE),
        ]]);

        $result = $this->planner()->plan(self::DOMAIN, $this->operator, '헤더 문구 바꿔줘', 'screen:main', [], 'header');

        $prompt = $this->requests[0];
        $this->assertStringContainsString('운영 헤더', $prompt->getUserPrompt());
        $this->assertStringContainsString('"tokens":[{"name":"site_name"', $prompt->getUserPrompt());
        $this->assertStringNotContainsString('메인 소개', $prompt->getUserPrompt(), '블록 행은 싣지 않는다');
        $this->assertStringContainsString('mubloPanelToggle', $prompt->getSystemPrompt());
        $tools = $prompt->getResponseSchema()['properties']['operations']['items']['properties']['tool']['enum'];
        $this->assertContains('frame.update', $tools);
        $this->assertContains('site.update', $tools);
        $this->assertNotContains('block.add', $tools);

        $this->assertNotNull($result['change_set_id']);
        $this->assertSame('운영 헤더', strip_tags((string) $this->site->frameStore->findPublished(self::DOMAIN, 'header')['html']), '미리보기 전에는 그대로');
    }

    public function testScreenModeOffersNoFrameToolsAndRejectsThem(): void
    {
        $this->answers[] = $this->answer([]);
        $this->planner()->plan(self::DOMAIN, $this->operator, '정리해줘', 'screen:main');
        $this->assertNotContains('frame.update', $this->requests[0]->getResponseSchema()['properties']['operations']['items']['properties']['tool']['enum']);
        $this->assertStringNotContainsString('frame.update', $this->requests[0]->getSystemPrompt());

        $op = ['op_id' => 'op_01', 'tool' => 'frame.revert', 'note' => '', 'target_json' => '{"part":"footer"}', 'input_json' => '{}'];
        $this->answers[] = $this->answer([$op]);
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->planner()->plan(self::DOMAIN, $this->operator, '푸터 되돌려', 'screen:main'));
        $this->answers[] = $this->answer([$op]);
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->planner()->plan(self::DOMAIN, $this->operator, '푸터 되돌려', 'screen:main', [], 'header'));
        $this->assertNull($this->site->frameStore->find(self::DOMAIN, 'footer'));
    }

    public function testSkinFrameStartsFromSeedAndFitsTheBudget(): void
    {
        $this->answers[] = $this->answer([]);
        $this->planner()->plan(self::DOMAIN, $this->operator, '푸터 정리', '', [], 'footer');
        $prompt = $this->requests[0];
        $this->assertStringContainsString('{{theme_switch}}', $prompt->getUserPrompt(), '스킨이면 시드가 출발점');
        $this->assertStringContainsString('"source":"skin"', $prompt->getUserPrompt());
        $this->assertLessThanOrEqual(SiteEditPromptBuilder::PROMPT_BUDGET, mb_strlen($prompt->getSystemPrompt() . $prompt->getUserPrompt()));
    }

    public function testOversizedFrameOrUnknownTargetIsRefusedWithoutCallingTheAi(): void
    {
        $this->site->frames->saveDraft(self::DOMAIN, 'footer', '<footer>' . str_repeat('가', SiteEditPromptBuilder::FRAME_MAX_CHARS) . '</footer>');
        $this->site->frames->publish(self::DOMAIN, 'footer');
        foreach (['footer', 'sidebar'] as $frame) {
            try {
                $this->planner()->plan(self::DOMAIN, $this->operator, '푸터 정리', '', [], $frame);
                $this->fail('AI 를 부르기 전에 거절해야 합니다.');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame([], $this->requests);
    }

    private function answer(array $operations, string $reply = '바꿨습니다.'): array
    {
        return ['reply' => $reply, 'summary' => 'AI 편집', 'operations' => $operations];
    }

    private function planner(?AiAssetService $assets = null): SiteEditPlanner
    {
        $gateway = new class ($this) implements AiGatewayInterface {
            public function __construct(private readonly SiteEditPlannerTest $test)
            {
            }

            public function isAvailable(int $domainId): bool
            {
                return $this->test->aiReady();
            }

            public function generate(int $domainId, AiRequest $request): AiResponse
            {
                return new AiResponse($this->test->answerFor($request), 'fake', 'fake-model');
            }
        };
        $pages = new class implements BlockPageQueryInterface {
            public function listByDomain(int $domainId): array
            {
                return [];
            }

            public function findActiveByCode(int $domainId, string $pageCode): ?BlockPage
            {
                return null;
            }
        };
        $snapshots = new SiteSnapshotBuilder(
            $this->site->engine,
            $this->site->settings,
            $this->site->blocks,
            $pages,
            $this->site->menus,
            new BlockColumnBuilder(\Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness::skins([]), SiteEditHarness::passThroughHtml()),
            new ContractRegistry(),
            null,
            $this->site->frames,
            SqliteFrameStore::passThroughDraft()
        );
        return new SiteEditPlanner($gateway, $snapshots, new SiteEditPromptBuilder(), $this->site->engine, $assets);
    }

    /** @internal 가짜 게이트웨이용 */
    public function aiReady(): bool
    {
        return $this->aiReady;
    }

    /**
     * @internal 가짜 게이트웨이용
     * @return array<string,mixed>
     */
    public function answerFor(AiRequest $request): array
    {
        $this->requests[] = $request;
        return array_shift($this->answers) ?? $this->answer([]);
    }
}
