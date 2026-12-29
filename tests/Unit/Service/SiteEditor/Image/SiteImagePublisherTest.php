<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Image;

use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteImagePublisherInterface;
use Mublo\Service\AI\AiAssetService;
use Mublo\Service\SiteEditor\Image\SiteImagePublisher;
use PHPUnit\Framework\TestCase;

/** 용도별 변환(크기·형식·자르기)과 공개 사본 파일을 GD 로 만든 실제 이미지로 확인한다. */
final class SiteImagePublisherTest extends TestCase
{
    private string $dir;
    /** @var array<int, array{asset: array<string, mixed>, path: string}> */
    private array $files = [];
    private SiteImagePublisher $publisher;

    protected function setUp(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD 가 필요합니다.');
        }
        $this->dir = sys_get_temp_dir() . '/mublo-site-images-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/private', 0755, true);
        $assets = $this->createMock(AiAssetService::class);
        $assets->method('findFile')->willReturnCallback(fn (int $domainId, int $assetId): ?array => $domainId === 7 ? ($this->files[$assetId] ?? null) : null);
        $this->publisher = new SiteImagePublisher($assets, $this->dir . '/public');
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && is_dir($this->dir)) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->dir);
        }
    }

    public function testLogoKeepsTransparencyAndShrinksWideImages(): void
    {
        $this->asset(1, $this->png(2400, 600, true));

        $out = $this->publisher->publish(7, 1, SiteImagePublisherInterface::PROFILE_LOGO);

        $this->assertSame([1200, 300], [$out['width'], $out['height']]);
        $this->assertMatchesRegularExpression('#^/storage/D7/site/ai/ai-[0-9a-f]{16}-logo\.png$#', $out['url']);
        $image = imagecreatefromstring((string) file_get_contents($this->file($out['url'])));
        $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 0, 0))['alpha'], '투명한 곳은 투명하게 남는다');
        $this->assertSame([], $out['warnings']);
    }

    public function testContentImagesKeepTheirRatioUpTo1920Wide(): void
    {
        $this->asset(20, $this->png(3000, 1500));
        $this->asset(21, $this->jpegWithExif(800, 600), 'jpg');

        $wide = $this->publisher->publish(7, 20, SiteImagePublisherInterface::PROFILE_CONTENT);
        $photo = $this->publisher->publish(7, 21, SiteImagePublisherInterface::PROFILE_CONTENT);

        $this->assertSame([1920, 960], [$wide['width'], $wide['height']]);
        $this->assertStringEndsWith('-content.png', $wide['url']);
        $this->assertSame([800, 600, IMAGETYPE_JPEG], array_slice(getimagesize($this->file($photo['url'])), 0, 3), '작은 사진은 그대로 크기, jpg 유지');
        $this->assertStringNotContainsString('Exif', (string) file_get_contents($this->file($photo['url'])));
        $this->assertSame(1, preg_match(SiteImagePublisherInterface::PUBLIC_PATH_PATTERN, $wide['url']), '블록 이미지 정리가 지우지 않는 경로');
    }

    public function testLogoGifIsCopiedAsIs(): void
    {
        $image = imagecreate(40, 20);
        imagecolorallocate($image, 10, 20, 30);
        ob_start();
        imagegif($image);
        $gif = (string) ob_get_clean();
        $this->asset(2, $gif, 'gif');

        $out = $this->publisher->publish(7, 2, SiteImagePublisherInterface::PROFILE_LOGO);

        $this->assertStringEndsWith('-logo.gif', $out['url']);
        $this->assertSame($gif, file_get_contents($this->file($out['url'])));
    }

    public function testIconsAreCenterSquaresWithWarnings(): void
    {
        $this->asset(3, $this->png(300, 100));

        $favicon = $this->publisher->publish(7, 3, SiteImagePublisherInterface::PROFILE_FAVICON);
        $appIcon = $this->publisher->publish(7, 3, SiteImagePublisherInterface::PROFILE_APP_ICON);

        $this->assertSame([64, 64], array_slice(getimagesize($this->file($favicon['url'])), 0, 2));
        $this->assertStringEndsWith('-favicon.png', $favicon['url']);
        $this->assertSame(['favicon: 정사각형이 아니어서 가운데를 잘랐습니다.'], $favicon['warnings']);
        $this->assertSame([192, 192], array_slice(getimagesize($this->file($appIcon['url'])), 0, 2));
        $this->assertStringEndsWith('-app-icon.png', $appIcon['url']);
        $this->assertContains('app_icon: 원본(100px)이 192px 보다 작아 흐릴 수 있습니다.', $appIcon['warnings']);
    }

    public function testOgImageIsCroppedTo1200x630JpegWithoutMetadata(): void
    {
        $this->asset(4, $this->jpegWithExif(2000, 2000), 'jpg');

        $out = $this->publisher->publish(7, 4, SiteImagePublisherInterface::PROFILE_OG_IMAGE);

        $path = $this->file($out['url']);
        $this->assertStringEndsWith('-og-image.jpg', $out['url']);
        $this->assertSame([1200, 630, IMAGETYPE_JPEG], array_slice(getimagesize($path), 0, 3));
        $this->assertStringNotContainsString('Exif', (string) file_get_contents($path), '다시 인코딩해 사진 정보를 지운다');
        $this->assertSame(['og_image: 공유 이미지 비율(1200×630)에 맞춰 가운데를 잘랐습니다.'], $out['warnings']);
    }

    public function testSmallOgImageIsNotEnlarged(): void
    {
        $this->asset(5, $this->png(381, 200));

        $out = $this->publisher->publish(7, 5, SiteImagePublisherInterface::PROFILE_OG_IMAGE);

        $this->assertSame([381, 200], [$out['width'], $out['height']]);
        $this->assertSame(['og_image: 원본이 작아(381px) SNS 에서 작은 미리보기로 보일 수 있습니다.'], $out['warnings']);
    }

    public function testSameAssetAndProfileGiveTheSameFile(): void
    {
        $this->asset(6, $this->png(100, 100));

        $first = $this->publisher->publish(7, 6, SiteImagePublisherInterface::PROFILE_FAVICON);
        $second = $this->publisher->publish(7, 6, SiteImagePublisherInterface::PROFILE_FAVICON);

        $this->assertSame($first['url'], $second['url']);
        $this->assertCount(1, glob($this->dir . '/public/D7/site/ai/*') ?: []);
    }

    public function testMissingAssetsAndNonImagesAreRejected(): void
    {
        $this->assertRejected('TARGET_NOT_FOUND', fn () => $this->publisher->publish(7, 99, SiteImagePublisherInterface::PROFILE_LOGO));
        $this->assertRejected('TARGET_NOT_FOUND', fn () => $this->publisher->assertPublishable(8, 1));

        $path = $this->dir . '/private/doc.pdf';
        file_put_contents($path, '%PDF-1.4');
        $this->files[10] = ['asset' => ['asset_id' => 10, 'kind' => 'document'], 'path' => $path];
        $this->assertRejected('OPERATION_INVALID', fn () => $this->publisher->assertPublishable(7, 10));

        $this->asset(11, 'not an image');
        $this->assertRejected('OPERATION_INVALID', fn () => $this->publisher->publish(7, 11, SiteImagePublisherInterface::PROFILE_FAVICON));
        $this->assertSame([], glob($this->dir . '/public/D7/site/ai/*') ?: []);
    }

    private function asset(int $id, string $bytes, string $extension = 'png'): void
    {
        $path = $this->dir . "/private/{$id}.{$extension}";
        file_put_contents($path, $bytes);
        $this->files[$id] = ['asset' => ['asset_id' => $id, 'kind' => 'image'], 'path' => $path];
    }

    private function file(string $url): string
    {
        return $this->dir . '/public/' . substr($url, strlen('/storage/'));
    }

    private function png(int $width, int $height, bool $transparentLeft = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 30, 90, 200, 0));
        if ($transparentLeft) {
            imagefilledrectangle($image, 0, 0, intdiv($width, 4), $height - 1, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        }
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    /** SOI 바로 뒤에 APP1(Exif) 조각을 끼운 jpg */
    private function jpegWithExif(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 80, 40));
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        $payload = "Exif\0\0" . 'MM' . str_repeat("\0", 20) . 'GPS-SECRET';
        $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
        return substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
    }

    private function assertRejected(string $code, callable $work): void
    {
        try {
            $work();
            $this->fail("{$code} 로 거절되어야 합니다.");
        } catch (SiteEditorOperationRejectedException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }
}
