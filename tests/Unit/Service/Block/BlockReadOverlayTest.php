<?php
declare(strict_types=1);

namespace Tests\Unit\Service\Block;

use Mublo\Contract\Block\BlockRowSnapshot;
use Mublo\Service\Block\BlockColumnPayloadNormalizer;
use Mublo\Service\Block\BlockContentSanitizer;
use Mublo\Service\Block\BlockReadOverlay;
use Mublo\Service\Block\BlockSkinService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BlockReadOverlayTest extends TestCase
{
    public function testEmptyOverlayIsDifferentFromNoOverlay(): void
    {
        $overlay = $this->overlay();

        $this->assertNull($overlay->positionRows(7, 'index', null, true));
        $this->assertTrue($overlay->replacePositionRows(7, 'index', null, true, [])->isSuccess());
        $this->assertSame([], $overlay->positionRows(7, 'index', null, true));

        $overlay->clear();
        $this->assertNull($overlay->positionRows(7, 'index', null, true));
    }

    public function testNormalizesPlacementAndAssignsStableDraftIds(): void
    {
        $overlay = $this->overlay();
        $draft = new BlockRowSnapshot(
            0,
            7,
            0,
            ['admin_title' => '새 블록'],
            [[
                'content_mode' => 'single',
                'is_active' => 1,
            ]]
        );

        $result = $overlay->replacePageRows(7, 30, [$draft]);
        $rows = $overlay->pageRows(30);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertNotNull($rows);
        $this->assertSame(-1, $rows[0]->rowId);
        $this->assertSame(30, $rows[0]->row['page_id']);
        $this->assertNull($rows[0]->row['position']);
        $this->assertSame(0, $rows[0]->row['sort_order']);
    }

    public function testRejectsSnapshotFromAnotherDomain(): void
    {
        $overlay = $this->overlay();
        $snapshot = new BlockRowSnapshot(1, 8, 1, [], []);

        $this->assertTrue($overlay->replacePageRows(7, 30, [$snapshot])->isFailure());
        $this->assertNull($overlay->pageRows(30));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function columnsTheEditorCannotSave(): array
    {
        return [
            '직접 입력 스크립트' => [['content_type' => 'html', 'content_config' => ['html' => '<p>a</p>', 'js' => 'run();']]],
            'include' => [['content_type' => 'include', 'content_config' => ['path' => 'a.php']]],
            '없어진 스킨' => [['content_type' => 'menu', 'content_skin' => 'gone', 'content_config' => ['a' => 1]]],
            '꺼진 확장의 타입' => [['content_type' => 'gone_type', 'content_config' => ['a' => 1]]],
        ];
    }

    /** @param array<string, mixed> $column */
    #[DataProvider('columnsTheEditorCannotSave')]
    public function testLiveRowsDoNotBlockTheNewRowNextToThem(array $column): void
    {
        $overlay = $this->overlay();
        $live = new BlockRowSnapshot(5, 7, 1, ['admin_title' => '운영'], [['column_id' => 9, 'is_active' => 1] + $column]);
        $draft = new BlockRowSnapshot(0, 7, 0, ['admin_title' => '새 블록'], [['content_mode' => 'single', 'is_active' => 1]]);

        $result = $overlay->replacePositionRows(7, 'index', null, true, [$live, $draft]);
        $rows = $overlay->positionRows(7, 'index', null, true);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame([5, -2], array_map(static fn (BlockRowSnapshot $r): int => $r->rowId, $rows ?? []));
        // 운영 화면과 같게 그리도록 내용은 그대로 남는다.
        $this->assertSame($column['content_type'], $rows[0]->columns[0]['content_type']);
        $this->assertSame($column['content_skin'] ?? null, $rows[0]->columns[0]['content_skin'] ?? null);
        foreach ($column['content_config'] as $key => $value) {
            $this->assertSame($value, $rows[0]->columns[0]['content_config'][$key]);
        }
    }

    public function testNewRowStillFollowsTheSavingRules(): void
    {
        $overlay = $this->overlay();
        $draft = new BlockRowSnapshot(0, 7, 0, [], [['content_type' => 'include', 'content_config' => ['path' => 'a.php']]]);

        $this->assertTrue($overlay->replacePositionRows(7, 'index', null, true, [$draft])->isFailure());
        $this->assertNull($overlay->positionRows(7, 'index', null, true));
    }

    private function overlay(): BlockReadOverlay
    {
        return new BlockReadOverlay(new BlockColumnPayloadNormalizer(
            new BlockContentSanitizer(),
            new BlockSkinService()
        ));
    }
}
