<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Block;

use Mublo\Contract\SiteEditor\ListItemsContentSchema;
use Mublo\Contract\SiteEditor\SiteEditorContentRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface;
use Mublo\Core\Block\BlockDisplayOptions;
use Mublo\Core\Block\BlockRegistry;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Enum\Block\BlockContentKind;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/**
 * 비 HTML 칸 — 공통부(스킨·제목·표시)는 코어가, 아이템·고유 설정은 타입 규격이 맡는다.
 */
final class ContentColumnSpecTest extends TestCase
{
    /** 게시판 최신글처럼: 스킨·아이템 1개·출력 개수·스타일·등장 효과, 고유 설정 없음 */
    private const LIST_TYPE = 'spec_test_list';
    /** 상품 자동 진열처럼: 아이템 없음, 고유 설정 있음, 스타일 없음 */
    private const CONFIG_TYPE = 'spec_test_config';
    /** 규격을 등록하지 않은 타입 */
    private const UNREGISTERED = 'spec_test_unregistered';

    private BlockColumnBuilder $builder;

    protected function setUp(): void
    {
        BlockRegistry::registerContentType(self::LIST_TYPE, BlockContentKind::PACKAGE->value, '목록', 'Mublo\\Core\\Block\\Renderer\\MenuRenderer', null, [
            'maxItems' => 1,
            'capabilities' => BlockRegistry::capabilities(skin: true, items: true, count: true, style: true, aos: true, customConfig: false),
        ]);
        BlockRegistry::registerContentType(self::CONFIG_TYPE, BlockContentKind::PACKAGE->value, '설정', 'Mublo\\Core\\Block\\Renderer\\MenuRenderer', null, [
            'capabilities' => BlockRegistry::capabilities(skin: true, items: false, count: true, style: false, aos: true, customConfig: true),
        ]);
        BlockRegistry::registerContentType(self::UNREGISTERED, BlockContentKind::PACKAGE->value, '미등록', 'Mublo\\Core\\Block\\Renderer\\MenuRenderer', null, [
            'capabilities' => BlockRegistry::capabilities(skin: true, items: true, count: true, style: true, aos: true, customConfig: false),
        ]);
        $this->builder = new BlockColumnBuilder(SiteEditHarness::skins(['basic', 'dark']), SiteEditHarness::passThroughHtml(), self::registry());
    }

    protected function tearDown(): void
    {
        foreach ([self::LIST_TYPE, self::CONFIG_TYPE, self::UNREGISTERED] as $type) {
            BlockRegistry::unregisterContentType($type);
        }
    }

    public static function registry(): ContractRegistry
    {
        $registry = new ContractRegistry();
        $registry->register(SiteEditorContentSchemaInterface::class, 'list', fn () => new ListItemsContentSchema(
            [self::LIST_TYPE],
            fn (int $domainId): array => [['id' => 'notice', 'label' => '공지사항'], ['id' => 'free', 'label' => '자유게시판']]
        ));
        $registry->register(SiteEditorContentSchemaInterface::class, 'config', fn () => new class implements SiteEditorContentSchemaInterface {
            public function supports(string $contentType): bool
            {
                return $contentType === 'spec_test_config';
            }

            public function describe(int $domainId, string $contentType): array
            {
                return ['config' => ['sort_order' => ['enum' => ['newest', 'popular']]], 'items' => ['mode' => 'none']];
            }

            public function normalizeConfig(int $domainId, string $contentType, ?array $current, array $patch): array
            {
                foreach ($patch as $key => $value) {
                    if ($key !== 'sort_order' || !in_array($value, ['newest', 'popular'], true)) {
                        throw new SiteEditorContentRejectedException("sort_order 만 newest/popular 로 고칠 수 있습니다: {$key}");
                    }
                }
                return array_replace($current ?? ['sort_order' => 'newest'], $patch);
            }

            public function itemCandidates(int $domainId, string $contentType, ?string $query, int $limit): array
            {
                return [];
            }

            public function normalizeItems(int $domainId, string $contentType, array $ids): array
            {
                throw new SiteEditorContentRejectedException('아이템 없음');
            }
        });
        return $registry;
    }

    public function testNewListColumnFillsDefaultsLikeTheAdminForm(): void
    {
        $column = $this->builder->build(7, 's', ['content_type' => self::LIST_TYPE, 'items' => ['notice']], 0);

        self::assertSame('basic', $column['content_skin']);
        self::assertSame(['notice'], $column['content_items']);
        // 관리자 행 폼이 새 칸에 쓰는 공통 키와 같은 모양
        self::assertSame(BlockDisplayOptions::DEFAULTS, $column['content_config']);
        // 종류(kind)는 저장 정규화기가 등록 정의로 채운다
        self::assertArrayNotHasKey('content_kind', $column);
        self::assertArrayNotHasKey('title_config', $column);
    }

    public function testNewColumnTakesSkinTitleAndDisplay(): void
    {
        $column = $this->builder->build(7, 's', [
            'content_type' => self::LIST_TYPE, 'skin' => 'dark', 'items' => ['free'],
            'title' => ['show' => true, 'text' => '자유 <b>글</b>', 'more_url' => '/board/free'],
            'display' => ['pc_count' => 6, 'pc_style' => 'slide', 'pc_cols' => 3, 'pc_autoplay' => 4000, 'aos' => 'fade-up'],
        ], 0);

        self::assertSame('dark', $column['content_skin']);
        self::assertSame(['show' => true, 'text' => '자유 글', 'more_url' => '/board/free'], $column['title_config']);
        self::assertSame(6, $column['content_config']['pc_count']);
        self::assertSame('slide', $column['content_config']['pc_style']);
        self::assertSame('3', $column['content_config']['pc_cols'], '행 폼처럼 문자열로 저장한다');
        self::assertSame(4000, $column['content_config']['pc_autoplay']);
        self::assertSame('fade-up', $column['content_config']['aos']);
    }

    /** 회귀: 같은 타입의 표시 설정만 고쳐도 스킨·아이템이 지워졌다. */
    public function testPatchingDisplayKeepsSkinItemsTitleAndOtherSettings(): void
    {
        $current = [
            'content_type' => self::LIST_TYPE, 'content_kind' => 'PACKAGE', 'content_skin' => 'studio-kinetic',
            'content_items' => ['notice'], 'title_config' => ['show' => true, 'text' => '공지', 'color' => '#111'],
            'content_config' => ['pc_count' => 5, 'mo_count' => 5, 'pc_style' => 'list', 'pc_cols' => '5'],
        ];

        $patched = $this->builder->patch(7, 's', $current, ['index' => 0, 'display' => ['pc_count' => 8]]);

        self::assertSame('studio-kinetic', $patched['content_skin'], '설치 목록에 없어도 이미 쓰던 스킨은 둔다');
        self::assertSame(['notice'], $patched['content_items']);
        self::assertSame('PACKAGE', $patched['content_kind']);
        self::assertSame($current['title_config'], $patched['title_config']);
        self::assertSame(['pc_count' => 8, 'mo_count' => 5, 'pc_style' => 'list', 'pc_cols' => '5'], $patched['content_config']);
    }

    public function testPatchingTitleMergesAndKeepsColorsTheAiCannotTouch(): void
    {
        $current = ['content_type' => self::LIST_TYPE, 'content_skin' => 'basic', 'content_items' => ['notice'],
            'title_config' => ['show' => true, 'text' => '공지', 'color' => '#111'], 'content_config' => []];

        $patched = $this->builder->patch(7, 's', $current, ['index' => 0, 'title' => ['text' => '알림', 'position' => 'center']]);

        self::assertSame(['show' => true, 'text' => '알림', 'color' => '#111', 'position' => 'center'], $patched['title_config']);
        self::assertSame(['notice'], $patched['content_items']);
    }

    public function testChangingTypeDropsTheOldTypesSkinItemsAndConfigButKeepsTheTitle(): void
    {
        $current = ['content_type' => self::LIST_TYPE, 'content_kind' => 'PACKAGE', 'content_skin' => 'dark', 'content_items' => ['notice'],
            'title_config' => ['show' => true, 'text' => '공지'], 'content_config' => ['pc_count' => 9]];

        $patched = $this->builder->patch(7, 's', $current, ['index' => 0, 'content_type' => self::CONFIG_TYPE, 'config' => ['sort_order' => 'popular']]);

        self::assertSame(self::CONFIG_TYPE, $patched['content_type']);
        self::assertSame('basic', $patched['content_skin']);
        self::assertArrayNotHasKey('content_items', $patched);
        self::assertArrayNotHasKey('content_kind', $patched);
        self::assertSame(['show' => true, 'text' => '공지'], $patched['title_config']);
        self::assertSame(array_replace(BlockDisplayOptions::DEFAULTS, ['sort_order' => 'popular']), $patched['content_config']);
    }

    public function testConfigIsSplitSoTheOwnerOnlySeesItsOwnKeys(): void
    {
        $current = ['content_type' => self::CONFIG_TYPE, 'content_skin' => 'basic',
            'content_config' => ['pc_count' => 3, 'sort_order' => 'newest', 'category_code' => 'A']];

        $patched = $this->builder->patch(7, 's', $current, ['index' => 0, 'config' => ['sort_order' => 'popular']]);

        self::assertSame(['pc_count' => 3, 'sort_order' => 'popular', 'category_code' => 'A'], $patched['content_config']);
    }

    public function testHtmlColumnCanChangeOnlyItsTitleAndKeepsItsBody(): void
    {
        $current = ['content_type' => 'html', 'content_config' => ['html' => '<p>본문</p>', 'css' => '.a{}', 'aos' => 'fade-up']];

        $patched = $this->builder->patch(7, 's', $current, ['index' => 0, 'title' => ['show' => true, 'text' => '소개']]);

        self::assertEquals($current['content_config'], $patched['content_config']);
        self::assertSame(['show' => true, 'text' => '소개'], $patched['title_config']);
    }

    public function testRewritingHtmlKeepsItsAnimationSetting(): void
    {
        $current = ['content_type' => 'html', 'content_config' => ['html' => '<p>본문</p>', 'css' => '', 'aos' => 'fade-up', 'aos_duration' => 800]];

        $patched = $this->builder->patch(7, 's', $current, ['index' => 0] + SiteEditHarness::htmlColumn('<p>새 본문</p>'));

        self::assertSame(['aos' => 'fade-up', 'aos_duration' => 800, 'html' => '<p>새 본문</p>', 'css' => ''], $patched['content_config']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function rejectedSpecs(): iterable
    {
        yield '없는 아이템' => [['content_type' => self::LIST_TYPE, 'items' => ['ghost']], '없는 아이템'];
        yield '아이템 없음' => [['content_type' => self::LIST_TYPE], '1개 이상'];
        yield 'maxItems 초과' => [['content_type' => self::LIST_TYPE, 'items' => ['notice', 'free']], '1개까지'];
        yield '설치 안 된 스킨' => [['content_type' => self::LIST_TYPE, 'items' => ['notice'], 'skin' => 'neon'], '쓸 수 있는 스킨: basic, dark'];
        yield '고유 설정 없는 타입에 config' => [['content_type' => self::LIST_TYPE, 'items' => ['notice'], 'config' => ['x' => 1]], '고유 설정이 없습니다'];
        yield '꺼진 표시 키' => [['content_type' => self::CONFIG_TYPE, 'display' => ['pc_style' => 'slide']], 'pc_style'];
        yield '모르는 표시 키' => [['content_type' => self::CONFIG_TYPE, 'display' => ['color' => 'red']], '없는 키'];
        yield '범위 밖 개수' => [['content_type' => self::CONFIG_TYPE, 'display' => ['pc_count' => 0]], '1~100'];
        yield '아이템 없는 타입에 items' => [['content_type' => self::CONFIG_TYPE, 'items' => ['a']], '아이템을 고르지 않습니다'];
        yield '규격 밖 고유 설정' => [['content_type' => self::CONFIG_TYPE, 'config' => ['sort_order' => 'random']], 'newest/popular'];
        yield '스크립트 링크' => [['content_type' => self::CONFIG_TYPE, 'title' => ['more_url' => 'javascript:alert(1)']], 'more_url'];
        yield '프로토콜 상대 링크' => [['content_type' => self::CONFIG_TYPE, 'title' => ['more_url' => '//evil.example']], 'more_url'];
        yield '제목 색' => [['content_type' => self::CONFIG_TYPE, 'title' => ['color' => '#f00']], '고칠 수 없는 키'];
    }

    /** @param array<string, mixed> $spec */
    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedSpecs')]
    public function testRejectsWhatTheSpecDoesNotAllow(array $spec, string $message): void
    {
        try {
            $this->builder->assertSpec(7, $spec, false);
            $this->builder->build(7, 's', $spec, 0);
            self::fail('거절되어야 합니다.');
        } catch (\Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException $e) {
            self::assertSame(SiteEditErrorCode::CONTENT_REJECTED, $e->errorCode, $e->getMessage());
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /** 엔진 전체: 추가 → 표시만 수정 → 묶음 되돌리기로 칸이 원래대로 돌아온다. */
    public function testEngineAddsPatchesAndRestoresAContentColumn(): void
    {
        $harness = new SiteEditHarness(self::registry(), null, SiteEditHarness::skins(['basic', 'dark']));
        $actor = \Mublo\Service\SiteEditor\SiteEditActor::admin(3, false);
        $added = $harness->applied(7, [SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'index']], ['columns' => [
            ['content_type' => self::LIST_TYPE, 'skin' => 'dark', 'items' => ['notice'], 'title' => ['show' => true, 'text' => '공지']],
        ]])], $actor);
        $rowId = $harness->blocks->listPositionRows(7, 'index')[0]->rowId;
        $before = $harness->blocks->getRow(7, $rowId)->columns;

        $patch = $harness->applied(7, [SiteEditHarness::op('op_01', 'block.update', ['row' => $rowId], ['columns' => [
            ['index' => 0, 'display' => ['pc_style' => 'slide']],
        ]])], $actor);
        $patched = $harness->blocks->getRow(7, $rowId)->columns[0];

        self::assertSame('dark', $patched['content_skin']);
        self::assertSame(['notice'], $patched['content_items']);
        self::assertSame('slide', $patched['content_config']['pc_style']);

        $harness->engine->restore(7, $patch, $actor);
        self::assertSame($before, $harness->blocks->getRow(7, $rowId)->columns);
        self::assertNotSame('', $added);
    }

    public function testLookupTypeShowsOnlyAFewCandidatesAndKeepsStoredNames(): void
    {
        $registry = new ContractRegistry();
        $registry->register(SiteEditorContentSchemaInterface::class, 'lookup', fn () => new class implements SiteEditorContentSchemaInterface {
            public function supports(string $contentType): bool
            {
                return $contentType === 'spec_test_list';
            }

            public function describe(int $domainId, string $contentType): array
            {
                return ['items' => ['mode' => 'lookup', 'min' => 1]];
            }

            public function normalizeConfig(int $domainId, string $contentType, ?array $current, array $patch): array
            {
                return $current ?? [];
            }

            public function itemCandidates(int $domainId, string $contentType, ?string $query, int $limit): array
            {
                return array_slice(array_map(static fn (int $i): array => ['id' => (string) $i, 'label' => "상품{$i}"], range(1, 30)), 0, $limit);
            }

            public function normalizeItems(int $domainId, string $contentType, array $ids): array
            {
                return array_map(static fn (string $id): array => ['id' => $id, 'label' => "상품{$id}", 'price' => '0원'], $ids);
            }
        });
        $builder = new BlockColumnBuilder(SiteEditHarness::skins(['basic']), SiteEditHarness::passThroughHtml(), $registry);

        $items = $builder->describeType(7, self::LIST_TYPE)['items'];
        self::assertCount(BlockColumnBuilder::LOOKUP_CANDIDATES, $items['candidates']);
        self::assertTrue($items['more']);
        self::assertCount(1, $builder->searchItems(7, self::LIST_TYPE, '상품', 1));

        $column = $builder->build(7, 's', ['content_type' => self::LIST_TYPE, 'items' => ['25']], 0);
        self::assertSame([['id' => '25', 'label' => '상품25', 'price' => '0원']], $column['content_items']);
        self::assertSame([['id' => '25', 'label' => '상품25']], $builder->describeColumn(7, $column)['items']);
    }

    public function testUnregisteredTypeCannotBeCreated(): void
    {
        SiteEditHarness::assertRejected(SiteEditErrorCode::CONTENT_REJECTED, fn () => $this->builder->assertSpec(7, ['content_type' => self::UNREGISTERED], false));
    }

    public function testHtmlColumnRejectsSkinAndItems(): void
    {
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->builder->assertSpec(7, ['skin' => 'basic'] + SiteEditHarness::htmlColumn('<p>a</p>'), false));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->builder->assertSpec(7, ['items' => ['a']] + SiteEditHarness::htmlColumn('<p>a</p>'), false));
    }

    public function testDescribesTypesForTheSnapshot(): void
    {
        $list = $this->builder->describeType(7, self::LIST_TYPE);
        $config = $this->builder->describeType(7, self::CONFIG_TYPE);

        self::assertSame(['basic', 'dark'], $list['skins']);
        self::assertSame(['mode' => 'list', 'min' => 1, 'max' => 1, 'candidates' => [['id' => 'notice', 'label' => '공지사항'], ['id' => 'free', 'label' => '자유게시판']]], $list['items']);
        self::assertContains('pc_style', $list['display']);
        self::assertArrayNotHasKey('config', $list);
        self::assertArrayNotHasKey('items', $config);
        self::assertSame(['pc_count', 'mo_count', 'aos', 'aos_duration'], $config['display']);
        self::assertSame(['sort_order' => ['enum' => ['newest', 'popular']]], $config['config']);
        self::assertNull($this->builder->describeType(7, self::UNREGISTERED));
    }

    public function testDescribesAColumnWithTheSameKeysAsTheSpec(): void
    {
        $view = $this->builder->describeColumn(7, [
            'content_type' => self::LIST_TYPE, 'content_skin' => 'dark', 'content_items' => '["notice","gone"]',
            'title_config' => ['show' => true, 'text' => '공지', 'size_pc' => 16],
            'content_config' => ['pc_count' => 5, 'pc_style' => 'list', 'legacy' => 1],
        ]);

        self::assertSame([
            'title' => ['show' => true, 'text' => '공지'],
            'skin' => 'dark',
            'items' => [['id' => 'notice', 'label' => '공지사항'], ['id' => 'gone']],
            'config' => ['legacy' => 1],
            'display' => ['pc_count' => 5, 'pc_style' => 'list'],
        ], $view);
    }
}
