<?php

namespace Tests\Unit\Service\Block;

use Mublo\Contract\Block\BlockReadOverlayInterface;
use Mublo\Contract\Block\BlockRowSnapshot;
use Mublo\Core\Container\DependencyContainer;
use Mublo\Entity\Block\BlockColumn;
use Mublo\Entity\Block\BlockRow;
use Mublo\Infrastructure\Cache\CacheInterface;
use Mublo\Repository\Block\BlockColumnRepository;
use Mublo\Repository\Block\BlockRowRepository;
use Mublo\Repository\Menu\MenuItemRepository;
use Mublo\Service\Block\BlockRenderService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class BlockRenderServiceTest extends TestCase
{
    public function testPositionOverlayBypassesDatabaseAndBothCacheLevels(): void
    {
        $rows = $this->createMock(BlockRowRepository::class);
        $rows->expects($this->never())->method('findByPosition');
        $columns = $this->createMock(BlockColumnRepository::class);
        $columns->expects($this->never())->method('findByRowForDomain');
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->never())->method('get');
        $cache->expects($this->never())->method('set');
        $overlay = $this->createMock(BlockReadOverlayInterface::class);
        $overlay->expects($this->once())
            ->method('positionRows')
            ->with(7, 'index', null, true)
            ->willReturn([new BlockRowSnapshot(
                -1,
                7,
                0,
                ['position' => 'index', 'section_id' => 'draft', 'is_active' => 1],
                [['content_mode' => 'single', 'is_active' => 1]]
            )]);
        $service = new BlockRenderService(
            $rows,
            $columns,
            $cache,
            $this->createMock(DependencyContainer::class),
            null,
            $overlay
        );

        $html = $service->renderPosition(7, 'index', null, true, true);

        $this->assertStringContainsString('id="draft"', $html);
        $this->assertStringContainsString('block-placeholder', $html);
    }

    public function testImageColumnWithBorderRadiusClipsOverflow(): void
    {
        $service = $this->makeService();

        $row = BlockRow::fromArray([
            'row_id' => 1,
            'domain_id' => 1,
            'width_type' => 1,
            'column_count' => 1,
            'column_margin' => 0,
        ]);

        $column = BlockColumn::fromArray([
            'column_id' => 1,
            'row_id' => 1,
            'domain_id' => 1,
            'column_index' => 0,
            'content_type' => 'image',
            'border_config' => json_encode([
                'width' => '1px',
                'color' => '#dddddd',
                'radius' => '12px',
            ]),
        ]);

        $style = $this->invoke($service, 'buildColumnStyle', [$column, $row, 1]);

        $this->assertStringContainsString('border: 1px solid #dddddd', $style);
        $this->assertStringContainsString('border-radius: 12px', $style);
        $this->assertStringContainsString('overflow: hidden', $style);
    }

    // ========================================
    // 빈 칸 backstop 플레이스홀더
    //
    // 렌더러가 ''를 반환해도 칸 영역을 유지한다. 블록 킷이 잡아준 구조가
    // 무너지지 않고, 렌더러 미설치 칸도 같은 경로로 처리된다.
    // ========================================

    public function testPublicEmptyColumnKeepsSlotWithoutLeakingEditorPlaceholder(): void
    {
        $service = $this->makeService();

        $html = $this->invoke($service, 'buildColumnHtml', [
            $this->makeEmptyColumn(),
            $this->makeRow(),
            1,
        ]);

        $this->assertStringNotContainsString('block-placeholder', $html);
        $this->assertStringContainsString('block-column', $html, '블록 킷이 잡아준 공간이 유지되어야 한다');
        $this->assertStringContainsString('block-column--empty', $html, '빈 칸은 1px로 접히지 않아야 한다');
        $this->assertNotSame('', $html, '빈 콘텐츠라도 칸이 사라지면 안 된다');
    }

    public function testPublicTypePlaceholderIsBlank(): void
    {
        $service = $this->makeService();

        $html = $this->invoke($service, 'renderTypePlaceholder', []);

        $this->assertSame('', $html);
    }

    public function testPublicEmptyContentPlaceholderIsBlank(): void
    {
        $service = $this->makeService();

        $html = $this->invoke($service, 'renderEmptyPlaceholder', []);

        $this->assertSame('', $html);
    }

    public function testEntityPreviewShowsEditorPlaceholder(): void
    {
        $service = $this->makeService();

        $html = $service->renderRowFromEntities($this->makeRow(), [$this->makeEmptyColumn()]);

        $this->assertStringContainsString('block-placeholder', $html);
        $this->assertStringContainsString('콘텐츠 타입을 선택하세요', $html);
    }

    public function testVisitorRenderDropsRowWhenEveryColumnIsEmpty(): void
    {
        $service = $this->makeService();

        $this->assertSame('', $service->renderRowFromEntities($this->makeRow(), [$this->makeEmptyColumn()], false));
        $this->assertStringContainsString(
            'block-placeholder',
            $service->renderRowFromEntities($this->makeRow(), [$this->makeEmptyColumn()]),
            '편집 미리보기는 계속 안내를 보여 준다(모드가 새지 않는다)'
        );
    }

    /**
     * 배경 띠·간격·앵커로 쓰는 빈 줄은 손님 화면에서도 남는다.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $column
     */
    #[DataProvider('decoratedEmptyRows')]
    public function testVisitorRenderKeepsDecoratedEmptyRow(array $row, array $column, bool $kept): void
    {
        $html = $this->makeService()->renderRowFromEntities(
            BlockRow::fromArray($row + ['row_id' => 1, 'domain_id' => 1, 'width_type' => 1, 'column_count' => 1, 'is_active' => 1]),
            [BlockColumn::fromArray($column + ['column_id' => 1, 'row_id' => 1, 'domain_id' => 1, 'column_index' => 0, 'is_active' => 1])],
            false
        );

        $this->assertSame($kept, $html !== '');
        $this->assertStringNotContainsString('block-placeholder', $html);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}> */
    public static function decoratedEmptyRows(): iterable
    {
        yield '배경색' => [['background_config' => '{"color":"#eeeeee"}'], [], true];
        yield '여백' => [['pc_padding' => '40px 0'], [], true];
        yield '모바일 여백' => [['mobile_margin' => '20px 0'], [], true];
        yield '앵커' => [['section_id' => 'contact'], [], true];
        yield '칸 배경' => [[], ['background_config' => '{"color":"#eeeeee"}'], true];
        yield '칸 테두리' => [[], ['border_config' => '{"width":"1px","color":"#dddddd"}'], true];
        yield '0 뿐인 여백' => [['pc_padding' => '0px 0px', 'pc_margin' => '0'], [], false];
        yield '숨긴 칸의 배경' => [[], ['background_config' => '{"color":"#eeeeee"}', 'is_active' => 0], false];
    }

    /** 일부 칸만 비면 줄과 빈 칸 자리를 그대로 둔다 — 옆 칸의 너비가 바뀌지 않게 */
    public function testVisitorRenderKeepsEmptySlotBesideFilledColumn(): void
    {
        $filled = BlockColumn::fromArray([
            'column_id' => 2, 'row_id' => 1, 'domain_id' => 1, 'column_index' => 1, 'is_active' => 1,
            'content_type' => 'html', 'content_kind' => 'CORE', 'content_skin' => 'basic',
            'content_config' => json_encode(['html' => '<p>본문</p>'], JSON_UNESCAPED_UNICODE),
        ]);

        $html = $this->makeService()->renderRowFromEntities($this->makeRow(), [$this->makeEmptyColumn(), $filled], false);

        $this->assertStringContainsString('<p>본문</p>', $html);
        $this->assertStringContainsString('id="bc-1"', $html);
        $this->assertStringContainsString('block-column--empty', $html);
    }

    public function testDomainInvalidationClearsRowHtmlCache(): void
    {
        $rows = $this->createMock(BlockRowRepository::class);
        $rows->method('findIdsByDomain')->with(3)->willReturn([11, 12]);
        $deleted = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('delete')->willReturnCallback(function (string $key) use (&$deleted): bool {
            $deleted[] = $key;
            return true;
        });

        (new BlockRenderService(
            $rows,
            $this->createMock(BlockColumnRepository::class),
            $cache,
            $this->createMock(DependencyContainer::class)
        ))->invalidateDomainCache(3);

        $this->assertContains('block:row:11', $deleted);
        $this->assertContains('block:row:12', $deleted);
    }

    /**
     * 플레이스홀더는 방문자·관리자 구분이 없으므로 캐시해도 안전하다.
     * (관리자 전용 렌더가 캐시에 섞이는 오염 경로가 존재하지 않는다)
     */
    public function testRowRenderUsesCacheWhenAvailable(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->once())->method('get')->willReturn(['h' => '<section>cached</section>']);

        $service = new BlockRenderService(
            $this->createMock(BlockRowRepository::class),
            $this->createMock(BlockColumnRepository::class),
            $cache,
            $this->createMock(DependencyContainer::class)
        );

        $this->assertSame('<section>cached</section>', $service->renderRow($this->makeRow(), true));
    }

    public function testColumnStyleAttributeIsEscapedAgainstBreakout(): void
    {
        $service = $this->makeService();

        $row = BlockRow::fromArray([
            'row_id' => 1,
            'domain_id' => 1,
            'width_type' => 1,
            'column_count' => 1,
            'column_margin' => 0,
        ]);

        // border color 에 심은 따옴표로 style 속성을 탈출해 onmouseover 를 주입하려는 시도.
        // 저장단 검증을 우회해 DB 에 남은 경우라도 출력단에서 이스케이프되어야 한다.
        $column = BlockColumn::fromArray([
            'column_id' => 1,
            'row_id' => 1,
            'domain_id' => 1,
            'column_index' => 0,
            'border_config' => json_encode([
                'width' => '1px',
                'style' => 'solid',
                'color' => '#fff" onmouseover="alert(1)',
            ]),
        ]);

        $html = $this->invoke($service, 'buildColumnHtml', [$column, $row, 1]);

        // 속성 탈출(진짜 따옴표로 닫히는 온이벤트)이 그대로 렌더되면 안 된다
        $this->assertStringNotContainsString('onmouseover="alert(1)"', $html);
        // 위험 문자는 엔티티로 이스케이프되어 style 값 안에 갇혀야 한다
        $this->assertStringContainsString('&quot;', $html);
    }

    /**
     * 전역 행(position_menu=NULL) 변경 시, 블록 행이 하나도 없는 메뉴의 목록 캐시도 지워야 한다.
     *
     * 목록 캐시는 결과가 빈 배열이어도 기록되므로(getRowsForPosition), 방문만 된 메뉴에도
     * :{menuCode} 키가 생긴다. 열거 소스가 block_rows 뿐이면 그런 메뉴가 누락되어
     * 전역 행을 추가·수정해도 그 메뉴에서만 TTL 만료 전까지 블록이 안 보인다.
     */
    public function testGlobalRowInvalidationClearsMenusWithoutOwnRows(): void
    {
        $rowRepository = $this->createMock(BlockRowRepository::class);
        // 블록 행이 배정된 메뉴는 about 뿐
        $rowRepository->method('getDistinctMenuCodes')->willReturn(['about']);

        // 메뉴 테이블에는 download 도 있다 — 자기 블록 행은 없지만 방문되어 빈 캐시가 남을 수 있다
        $menuRepository = $this->createMock(MenuItemRepository::class);
        $menuRepository->method('findMenuCodesByDomain')->willReturn(['about', 'download']);

        $container = $this->createMock(DependencyContainer::class);
        $container->method('canResolve')->with(MenuItemRepository::class)->willReturn(true);
        $container->method('get')->with(MenuItemRepository::class)->willReturn($menuRepository);

        $deleted = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('delete')->willReturnCallback(function (string $key) use (&$deleted): bool {
            $deleted[] = $key;
            return true;
        });

        $service = new BlockRenderService(
            $rowRepository,
            $this->createMock(BlockColumnRepository::class),
            $cache,
            $container
        );

        $service->invalidateRowRelatedCache(BlockRow::fromArray([
            'row_id' => 47,
            'domain_id' => 1,
            'position' => 'right',
            'position_menu' => null,
            'width_type' => 1,
            'column_count' => 1,
        ]));

        $this->assertContains('block:ids:pos:1:right:download', $deleted);
        $this->assertContains('block:ids:pos:1:right:about', $deleted);
        $this->assertContains('block:ids:pos:1:right', $deleted);
    }

    public function testInvalidateRowCacheDeletesEveryRecordedContextVariant(): void
    {
        $deleted = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')
            ->with('block:row-variants:47')
            ->willReturn(['brand-a', 'brand-b']);
        $cache->method('delete')->willReturnCallback(function (string $key) use (&$deleted): bool {
            $deleted[] = $key;
            return true;
        });

        $service = new BlockRenderService(
            $this->createMock(BlockRowRepository::class),
            $this->createMock(BlockColumnRepository::class),
            $cache,
            $this->createMock(DependencyContainer::class)
        );

        $service->invalidateRowCache(47);

        $this->assertSame([
            'block:row:47',
            'block:row:47:brand-a',
            'block:row:47:brand-b',
            'block:row-variants:47',
        ], $deleted);
    }

    // ========================================
    // Helpers
    // ========================================

    private function makeService(): BlockRenderService
    {
        return new BlockRenderService(
            $this->createMock(BlockRowRepository::class),
            $this->createMock(BlockColumnRepository::class),
            $this->createMock(CacheInterface::class),
            $this->createMock(DependencyContainer::class)
        );
    }

    private function makeRow(): BlockRow
    {
        return BlockRow::fromArray([
            'row_id' => 1,
            'domain_id' => 1,
            'width_type' => 1,
            'column_count' => 1,
            'column_margin' => 0,
            'is_active' => 1,
        ]);
    }

    /**
     * content_type이 없어 렌더 결과가 빈 문자열이 되는 칸
     */
    private function makeEmptyColumn(): BlockColumn
    {
        return BlockColumn::fromArray([
            'column_id' => 1,
            'row_id' => 1,
            'domain_id' => 1,
            'column_index' => 0,
            'content_type' => null,
            'is_active' => 1,
        ]);
    }

    private function invoke(BlockRenderService $service, string $method, array $args): mixed
    {
        $reflection = (new ReflectionClass($service))->getMethod($method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($service, $args);
    }
}
