<?php
declare(strict_types=1);

namespace Tests\Unit\Core\Block;

use InvalidArgumentException;
use Mublo\Core\Block\BlockDisplayOptions;
use PHPUnit\Framework\TestCase;

final class BlockDisplayOptionsTest extends TestCase
{
    private const ALL = ['count' => true, 'style' => true, 'aos' => true];

    public function testNormalizesToTheShapeTheRowFormSaves(): void
    {
        self::assertSame(
            ['pc_cols' => '6', 'mo_cols' => 'auto', 'pc_autoplay' => 0, 'aos' => null, 'pc_loop' => true],
            BlockDisplayOptions::normalize(self::ALL, ['pc_cols' => 6, 'mo_cols' => 'auto', 'pc_autoplay' => false, 'aos' => '', 'pc_loop' => true])
        );
    }

    public function testOnlyKeysOfEnabledCapabilities(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BlockDisplayOptions::normalize(['count' => true], ['aos' => 'fade-up']);
    }

    public function testRejectsAutoplayFasterThanASecond(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BlockDisplayOptions::normalize(self::ALL, ['pc_autoplay' => 200]);
    }

    public function testDefaultsCoverEveryKey(): void
    {
        self::assertEqualsCanonicalizing(BlockDisplayOptions::allKeys(), array_keys(BlockDisplayOptions::DEFAULTS));
    }

    /** 관리자 행 폼의 선택지와 이 정본이 어긋나면 AI 와 운영자가 다른 값을 쓰게 된다. */
    public function testMatchesTheChoicesOfTheAdminRowForm(): void
    {
        $form = (string) file_get_contents(dirname(__DIR__, 4) . '/views/Admin/Blockrow/Form.php');

        preg_match('#<select id="modal_aos_effect".*?</select>#s', $form, $aos);
        preg_match_all('#value="([^"]+)"#', $aos[0] ?? '', $effects);
        self::assertSame(BlockDisplayOptions::AOS_EFFECTS, $effects[1]);

        preg_match('#<select id="modal_pc_style".*?</select>#s', $form, $style);
        preg_match_all('#value="([^"]+)"#', $style[0] ?? '', $styles);
        self::assertSame(BlockDisplayOptions::STYLES, $styles[1]);

        foreach (['modal_content_count_pc' => ['min' => BlockDisplayOptions::MIN_COUNT, 'max' => BlockDisplayOptions::MAX_COUNT],
                  'modal_aos_duration' => ['min' => BlockDisplayOptions::MIN_AOS_DURATION, 'max' => BlockDisplayOptions::MAX_AOS_DURATION]] as $id => $range) {
            self::assertMatchesRegularExpression('#id="' . $id . '"[^>]*min="' . $range['min'] . '" max="' . $range['max'] . '"#', $form);
        }
    }
}
