<?php
declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Image;

use Mublo\Infrastructure\Image\ImageProcessor;
use PHPUnit\Framework\TestCase;

/**
 * 아주 큰 이미지를 열다 memory_limit 를 넘겨 요청 전체가 죽지 않게, 열기 전에 어림하고 한도를 올린다
 */
final class ImageMemoryGuardTest extends TestCase
{
    private const MB = 1024 * 1024;

    public function testParsesMemoryLimit(): void
    {
        self::assertSame(256 * self::MB, ImageProcessor::memoryLimitBytes('256M'));
        self::assertSame(1024 * self::MB, ImageProcessor::memoryLimitBytes('1g'));
        self::assertSame(512 * 1024, ImageProcessor::memoryLimitBytes('512K'));
        self::assertSame(134217728, ImageProcessor::memoryLimitBytes('134217728'));
        self::assertSame(0, ImageProcessor::memoryLimitBytes('-1'));
    }

    /** 세로로 긴 1200×12714 이미지를 같은 크기 WebP 로 바꿀 때 실측 최대치는 픽셀당 17.8바이트(약 259MB) */
    public function testEstimateCoversMeasuredPeakOfSameSizeConversion(): void
    {
        $measured = (int) (1200 * 12714 * 17.8);

        self::assertGreaterThanOrEqual($measured, ImageProcessor::estimateMemory(1200, 12714));
    }

    /** 2,400만 화소 사진의 썸네일은 실측 약 100MB — 지나치게 크게 잡아 건너뛰면 안 된다 */
    public function testThumbnailOfCameraPhotoStaysCheap(): void
    {
        $bytes = ImageProcessor::estimateMemory(6000, 4000, 800, 600, false);

        self::assertGreaterThanOrEqual((int) (6000 * 4000 * 4.2), $bytes);
        self::assertLessThan(128 * self::MB, $bytes);
    }

    public function testEnoughMemoryDoesNotTouchLimit(): void
    {
        $raised = null;

        self::assertTrue(ImageProcessor::reserveMemory(100 * self::MB, 256 * self::MB, 20 * self::MB, $this->raiser($raised)));
        self::assertNull($raised);
    }

    public function testRaisesLimitOnlyAsMuchAsNeeded(): void
    {
        $raised = null;

        self::assertTrue(ImageProcessor::reserveMemory(300 * self::MB, 256 * self::MB, 20 * self::MB, $this->raiser($raised)));
        self::assertSame(320 * self::MB, $raised);
    }

    public function testSkipsWhenOverCeiling(): void
    {
        $raised = null;

        self::assertFalse(ImageProcessor::reserveMemory(800 * self::MB, 256 * self::MB, 20 * self::MB, $this->raiser($raised)));
        self::assertNull($raised);
    }

    public function testSkipsWhenLimitCannotBeRaised(): void
    {
        self::assertFalse(ImageProcessor::reserveMemory(300 * self::MB, 256 * self::MB, 20 * self::MB, fn(int $bytes): bool => false));
    }

    public function testUnlimitedMemoryIsAlwaysEnough(): void
    {
        self::assertTrue(ImageProcessor::reserveMemory(5000 * self::MB, 0, 20 * self::MB));
    }

    private function raiser(?int &$raised): \Closure
    {
        return function (int $bytes) use (&$raised): bool {
            $raised = $bytes;

            return true;
        };
    }
}
