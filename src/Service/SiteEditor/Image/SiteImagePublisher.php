<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Image;

use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteImagePublisherInterface;
use Mublo\Service\AI\AiAssetService;

/**
 * AI 자산 이미지를 용도별로 변환해 public/storage/D{도메인}/site/ai/ 에 사본을 만든다.
 *
 * 크기 상한은 관리자 '로고 및 SEO' 업로드와 같다(로고 2MB, 파비콘 512KB, 앱 아이콘 1MB, 공유 이미지 5MB). 본문 이미지는 5MB.
 * 파일명은 결과 내용의 해시(ai-{해시16}-{용도}.{확장자})라 같은 결과는 한 번만 쓴다.
 */
final class SiteImagePublisher implements SiteImagePublisherInterface
{
    private const MAX_PIXELS = 40_000_000;
    private const LOGO_MAX_WIDTH = 1200;
    private const CONTENT_MAX_WIDTH = 1920;
    private const OG_WIDTH = 1200;
    private const OG_HEIGHT = 630;
    private const MAX_BYTES = [
        self::PROFILE_LOGO => 2 * 1024 * 1024,
        self::PROFILE_FAVICON => 512 * 1024,
        self::PROFILE_APP_ICON => 1024 * 1024,
        self::PROFILE_OG_IMAGE => 5 * 1024 * 1024,
        self::PROFILE_CONTENT => 5 * 1024 * 1024,
    ];
    private const ICON_SIZES = [self::PROFILE_FAVICON => 64, self::PROFILE_APP_ICON => 192];

    private readonly string $storagePath;

    public function __construct(
        private readonly AiAssetService $assets,
        ?string $publicStoragePath = null
    ) {
        $this->storagePath = rtrim($publicStoragePath ?? (defined('MUBLO_PUBLIC_STORAGE_PATH') ? MUBLO_PUBLIC_STORAGE_PATH : 'public/storage'), '/');
    }

    public function publish(int $domainId, int $assetId, string $profile): array
    {
        if (!isset(self::MAX_BYTES[$profile])) {
            throw new \InvalidArgumentException("Unknown site image profile: {$profile}");
        }
        $found = $this->find($domainId, $assetId);
        $bytes = (string) file_get_contents($found['path']);
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw $this->invalid("AI 자산 {$assetId} 를 이미지로 읽을 수 없습니다.");
        }
        [$width, $height] = [(int) $info[0], (int) $info[1]];
        if ($width * $height > self::MAX_PIXELS) {
            throw $this->invalid("AI 자산 {$assetId} 는 너무 큰 이미지입니다({$width}×{$height}). 4천만 화소 이하로 줄여 올려 주세요.");
        }

        $warnings = [];
        if (in_array($profile, [self::PROFILE_LOGO, self::PROFILE_CONTENT], true) && ($info[2] ?? null) === IMAGETYPE_GIF && strlen($bytes) <= self::MAX_BYTES[$profile]) {
            // 움직이는 gif 를 지키려고 다시 인코딩하지 않는다(gif 에는 EXIF 가 없다).
            [$out, $extension, $outW, $outH] = [$bytes, 'gif', $width, $height];
        } else {
            [$out, $extension, $outW, $outH] = $this->convert($bytes, $profile, $width, $height, $warnings);
        }
        if (strlen($out) > self::MAX_BYTES[$profile]) {
            throw $this->invalid(sprintf('%s 용으로 바꾼 이미지가 %dKB 를 넘습니다. 더 작은 이미지를 써 주세요.', $profile, intdiv(self::MAX_BYTES[$profile], 1024)));
        }

        $relative = sprintf('D%d/site/ai/ai-%s-%s.%s', $domainId, substr(hash('sha256', $out), 0, 16), str_replace('_', '-', $profile), $extension);
        $full = $this->storagePath . '/' . $relative;
        if (!is_file($full)) {
            $dir = dirname($full);
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException('이미지 저장 폴더를 만들 수 없습니다.');
            }
            $temp = $full . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($temp, $out) === false || !rename($temp, $full)) {
                @unlink($temp);
                throw new \RuntimeException('이미지를 저장하지 못했습니다.');
            }
        }
        return ['url' => '/storage/' . $relative, 'width' => $outW, 'height' => $outH, 'warnings' => $warnings];
    }

    public function assertPublishable(int $domainId, int $assetId): void
    {
        $this->find($domainId, $assetId);
    }

    /** @return array{asset: array<string, mixed>, path: string} */
    private function find(int $domainId, int $assetId): array
    {
        $found = $assetId > 0 ? $this->assets->findFile($domainId, $assetId) : null;
        if ($found === null) {
            throw new SiteEditorOperationRejectedException('TARGET_NOT_FOUND', "AI 자산 {$assetId} 를 찾을 수 없습니다.", 'asset:' . $assetId);
        }
        if (($found['asset']['kind'] ?? '') !== 'image') {
            throw $this->invalid("AI 자산 {$assetId} 는 이미지가 아닙니다.");
        }
        return $found;
    }

    /**
     * @param list<string> $warnings
     * @return array{0:string,1:string,2:int,3:int} 바이트, 확장자, 가로, 세로
     */
    private function convert(string $bytes, string $profile, int $width, int $height, array &$warnings): array
    {
        $source = @imagecreatefromstring($bytes);
        if (!$source instanceof \GdImage) {
            throw $this->invalid('이 서버에서 읽을 수 없는 이미지 형식입니다.');
        }
        $type = getimagesizefromstring($bytes)[2] ?? null;

        if ($profile === self::PROFILE_LOGO || $profile === self::PROFILE_CONTENT) {
            $maxWidth = $profile === self::PROFILE_LOGO ? self::LOGO_MAX_WIDTH : self::CONTENT_MAX_WIDTH;
            [$w, $h] = $width > $maxWidth
                ? [$maxWidth, max(1, (int) round($height * $maxWidth / $width))]
                : [$width, $height];
            $image = $this->resample($source, 0, 0, $width, $height, $w, $h, true);
            [$out, $ext] = match ($type) {
                IMAGETYPE_JPEG => [$this->encode($image, 'jpg'), 'jpg'],
                IMAGETYPE_WEBP => function_exists('imagewebp') ? [$this->encode($image, 'webp'), 'webp'] : [$this->encode($image, 'png'), 'png'],
                default => [$this->encode($image, 'png'), 'png'],
            };
            return [$out, $ext, $w, $h];
        }

        if (isset(self::ICON_SIZES[$profile])) {
            $size = self::ICON_SIZES[$profile];
            $side = min($width, $height);
            if ($width !== $height) {
                $warnings[] = "{$profile}: 정사각형이 아니어서 가운데를 잘랐습니다.";
            }
            if ($side < $size) {
                $warnings[] = "{$profile}: 원본({$side}px)이 {$size}px 보다 작아 흐릴 수 있습니다.";
            }
            $image = $this->resample($source, intdiv($width - $side, 2), intdiv($height - $side, 2), $side, $side, $size, $size, true);
            return [$this->encode($image, 'png'), 'png', $size, $size];
        }

        // 공유 이미지 — 1.91:1 가운데 자르기, 흰 바탕(jpg 는 투명도가 없다).
        $ratio = self::OG_WIDTH / self::OG_HEIGHT;
        [$cropW, $cropH] = $width / $height > $ratio
            ? [max(1, (int) round($height * $ratio)), $height]
            : [$width, max(1, (int) round($width / $ratio))];
        if (abs($width / $height - $ratio) > 0.02) {
            $warnings[] = 'og_image: 공유 이미지 비율(1200×630)에 맞춰 가운데를 잘랐습니다.';
        }
        if ($cropW < 600) {
            $warnings[] = "og_image: 원본이 작아({$cropW}px) SNS 에서 작은 미리보기로 보일 수 있습니다.";
        }
        [$w, $h] = $cropW > self::OG_WIDTH ? [self::OG_WIDTH, self::OG_HEIGHT] : [$cropW, $cropH];
        $image = $this->resample($source, intdiv($width - $cropW, 2), intdiv($height - $cropH, 2), $cropW, $cropH, $w, $h, false);
        return [$this->encode($image, 'jpg'), 'jpg', $w, $h];
    }

    private function resample(\GdImage $source, int $x, int $y, int $srcW, int $srcH, int $w, int $h, bool $alpha): \GdImage
    {
        $image = imagecreatetruecolor($w, $h);
        if ($alpha) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        } else {
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        }
        imagecopyresampled($image, $source, 0, 0, $x, $y, $w, $h, $srcW, $srcH);
        return $image;
    }

    private function encode(\GdImage $image, string $format): string
    {
        ob_start();
        $ok = match ($format) {
            'jpg' => imagejpeg($image, null, 85),
            'webp' => imagewebp($image, null, 88),
            default => imagepng($image, null, 6),
        };
        $out = (string) ob_get_clean();
        if (!$ok || $out === '') {
            throw new \RuntimeException('이미지를 변환하지 못했습니다.');
        }
        return $out;
    }

    private function invalid(string $message): SiteEditorOperationRejectedException
    {
        return new SiteEditorOperationRejectedException('OPERATION_INVALID', $message);
    }
}
