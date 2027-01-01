<?php
declare(strict_types=1);
namespace Mublo\Infrastructure\Image;

/**
 * ImageProcessor
 *
 * 이미지 처리 인프라 클래스
 * - 썸네일 생성
 * - 리사이즈
 * - 크롭
 * - 워터마크
 * - 품질 압축
 *
 * GD 라이브러리 사용 (PHP 기본 내장)
 */
class ImageProcessor
{
    private array $supportedTypes = [
        'jpg' => IMAGETYPE_JPEG,
        'jpeg' => IMAGETYPE_JPEG,
        'png' => IMAGETYPE_PNG,
        'gif' => IMAGETYPE_GIF,
        'webp' => IMAGETYPE_WEBP,
    ];

    /**
     * 썸네일 생성
     *
     * @param string $sourcePath 원본 이미지 경로
     * @param string $destPath 저장 경로
     * @param int $width 썸네일 너비
     * @param int $height 썸네일 높이 (0이면 비율 유지)
     * @param int $quality 품질 (1-100)
     * @return bool
     */
    public function thumbnail(
        string $sourcePath,
        string $destPath,
        int $width,
        int $height = 0,
        int $quality = 85
    ): bool {
        $info = $this->getImageInfo($sourcePath);
        if (!$info) {
            return false;
        }

        // 높이가 0이면 비율 유지
        if ($height === 0) {
            $height = (int) ($info['height'] * ($width / $info['width']));
        }

        return $this->resize($sourcePath, $destPath, $width, $height, $quality);
    }

    /**
     * 이미지 리사이즈
     *
     * @param string $sourcePath 원본 이미지 경로
     * @param string $destPath 저장 경로
     * @param int $width 너비
     * @param int $height 높이
     * @param int $quality 품질 (1-100)
     * @param int|null $outputType 저장 포맷(IMAGETYPE_*). null이면 원본 타입 유지
     * @return bool
     */
    public function resize(
        string $sourcePath,
        string $destPath,
        int $width,
        int $height,
        int $quality = 85,
        ?int $outputType = null
    ): bool {
        $source = $this->loadImage($sourcePath, $width, $height);
        if (!$source) {
            return false;
        }

        $info = $this->getImageInfo($sourcePath);
        if (!$info) {
            imagedestroy($source);
            return false;
        }

        $saveType = $outputType ?? $info['type'];

        // 새 이미지 생성
        $dest = imagecreatetruecolor($width, $height);
        if (!$dest) {
            imagedestroy($source);
            return false;
        }

        // 투명도 유지 (PNG, GIF, WebP) — 알파 저장 가능 여부는 저장 포맷이 결정한다
        $this->preserveTransparency($dest, $saveType);

        // 리사이즈
        imagecopyresampled(
            $dest, $source,
            0, 0, 0, 0,
            $width, $height,
            $info['width'], $info['height']
        );

        // 저장
        $result = $this->saveImage($dest, $destPath, $saveType, $quality);

        imagedestroy($source);
        imagedestroy($dest);

        return $result;
    }

    /**
     * 비율 유지 리사이즈 (최대 크기 제한)
     *
     * @param string $sourcePath 원본 이미지 경로
     * @param string $destPath 저장 경로
     * @param int $maxWidth 최대 너비
     * @param int $maxHeight 최대 높이
     * @param int $quality 품질
     * @return bool
     */
    public function resizeWithinBounds(
        string $sourcePath,
        string $destPath,
        int $maxWidth,
        int $maxHeight,
        int $quality = 85
    ): bool {
        $info = $this->getImageInfo($sourcePath);
        if (!$info) {
            return false;
        }

        // 이미 최대 크기 이내면 복사만
        if ($info['width'] <= $maxWidth && $info['height'] <= $maxHeight) {
            return copy($sourcePath, $destPath);
        }

        // 비율 계산
        $ratioW = $maxWidth / $info['width'];
        $ratioH = $maxHeight / $info['height'];
        $ratio = min($ratioW, $ratioH);

        $newWidth = (int) ($info['width'] * $ratio);
        $newHeight = (int) ($info['height'] * $ratio);

        return $this->resize($sourcePath, $destPath, $newWidth, $newHeight, $quality);
    }

    /**
     * 이 GD 가 WebP 를 인코딩할 수 있는가.
     *
     * WebP 는 별도 PHP 확장이 아니라 GD 의 컴파일 타임 옵션이라
     * `extension_loaded('gd')` 로는 알 수 없다. 포맷 정책(이미지 포맷 정책 문서):
     * WebP 는 선택(용량 최적화) — 출력 포맷을 고르는 자리는 이 검사로 분기하고,
     * 없으면 PNG 로 폴백한다.
     */
    public function supportsWebp(): bool
    {
        return function_exists('imagewebp');
    }

    /**
     * WebP 고정 포맷 리사이즈.
     *
     * 기존 resize()는 원본 타입을 유지하므로, 블록 킷 스크린샷처럼 출력 포맷이
     * 고정되어야 하는 경로에서는 이 메서드를 사용한다.
     */
    public function resizeToWebp(
        string $sourcePath,
        string $destPath,
        int $width,
        int $height,
        int $quality = 85
    ): bool {
        if (!$this->supportsWebp()) {
            return false;
        }

        return $this->resize($sourcePath, $destPath, $width, $height, $quality, IMAGETYPE_WEBP);
    }

    /**
     * PNG 고정 포맷 리사이즈 — WebP 미지원 GD 의 폴백 출력.
     */
    public function resizeToPng(
        string $sourcePath,
        string $destPath,
        int $width,
        int $height,
        int $quality = 85
    ): bool {
        return $this->resize($sourcePath, $destPath, $width, $height, $quality, IMAGETYPE_PNG);
    }

    /**
     * 이미지 크롭
     *
     * @param string $sourcePath 원본 이미지 경로
     * @param string $destPath 저장 경로
     * @param int $x 시작 X 좌표
     * @param int $y 시작 Y 좌표
     * @param int $width 크롭 너비
     * @param int $height 크롭 높이
     * @param int $quality 품질
     * @return bool
     */
    public function crop(
        string $sourcePath,
        string $destPath,
        int $x,
        int $y,
        int $width,
        int $height,
        int $quality = 85
    ): bool {
        $source = $this->loadImage($sourcePath, $width, $height);
        if (!$source) {
            return false;
        }

        $info = $this->getImageInfo($sourcePath);
        if (!$info) {
            imagedestroy($source);
            return false;
        }

        // 범위 검증
        if ($x < 0 || $y < 0 || $x + $width > $info['width'] || $y + $height > $info['height']) {
            imagedestroy($source);
            return false;
        }

        // 크롭
        $dest = imagecrop($source, [
            'x' => $x,
            'y' => $y,
            'width' => $width,
            'height' => $height,
        ]);

        if (!$dest) {
            imagedestroy($source);
            return false;
        }

        $result = $this->saveImage($dest, $destPath, $info['type'], $quality);

        imagedestroy($source);
        imagedestroy($dest);

        return $result;
    }

    /**
     * 중앙 기준 정사각형 크롭
     *
     * @param string $sourcePath 원본 이미지 경로
     * @param string $destPath 저장 경로
     * @param int $size 정사각형 크기
     * @param int $quality 품질
     * @return bool
     */
    public function cropSquare(
        string $sourcePath,
        string $destPath,
        int $size,
        int $quality = 85
    ): bool {
        $info = $this->getImageInfo($sourcePath);
        if (!$info) {
            return false;
        }

        // 작은 쪽 기준으로 정사각형 크롭
        $cropSize = min($info['width'], $info['height']);
        $x = (int) (($info['width'] - $cropSize) / 2);
        $y = (int) (($info['height'] - $cropSize) / 2);

        // 먼저 정사각형으로 크롭
        $tempPath = $sourcePath . '.tmp';
        if (!$this->crop($sourcePath, $tempPath, $x, $y, $cropSize, $cropSize, 100)) {
            return false;
        }

        // 원하는 크기로 리사이즈
        $result = $this->resize($tempPath, $destPath, $size, $size, $quality);

        // 임시 파일 삭제
        if (file_exists($tempPath)) {
            unlink($tempPath);
        }

        return $result;
    }

    /**
     * 워터마크 추가
     *
     * @param string $sourcePath 원본 이미지 경로
     * @param string $destPath 저장 경로
     * @param string $watermarkPath 워터마크 이미지 경로
     * @param string $position 위치 (top-left, top-right, bottom-left, bottom-right, center)
     * @param int $opacity 투명도 (0-100)
     * @param int $padding 여백 (px)
     * @param int $quality 품질
     * @return bool
     */
    public function watermark(
        string $sourcePath,
        string $destPath,
        string $watermarkPath,
        string $position = 'bottom-right',
        int $opacity = 50,
        int $padding = 10,
        int $quality = 85
    ): bool {
        $source = $this->loadImage($sourcePath);
        $watermark = $this->loadImage($watermarkPath);

        if (!$source || !$watermark) {
            if ($source) imagedestroy($source);
            if ($watermark) imagedestroy($watermark);
            return false;
        }

        $info = $this->getImageInfo($sourcePath);
        if (!$info) {
            imagedestroy($source);
            imagedestroy($watermark);
            return false;
        }

        $srcWidth = $info['width'];
        $srcHeight = $info['height'];
        $wmWidth = imagesx($watermark);
        $wmHeight = imagesy($watermark);

        // 위치 계산
        [$x, $y] = $this->calculateWatermarkPosition(
            $srcWidth, $srcHeight,
            $wmWidth, $wmHeight,
            $position, $padding
        );

        // 워터마크 합성
        imagecopymerge($source, $watermark, $x, $y, 0, 0, $wmWidth, $wmHeight, $opacity);

        $result = $this->saveImage($source, $destPath, $info['type'], $quality);

        imagedestroy($source);
        imagedestroy($watermark);

        return $result;
    }

    /**
     * 이미지 압축 (품질 조정)
     *
     * @param string $sourcePath 원본 이미지 경로
     * @param string $destPath 저장 경로
     * @param int $quality 품질 (1-100)
     * @return bool
     */
    public function compress(string $sourcePath, string $destPath, int $quality = 80): bool
    {
        $info = $this->getImageInfo($sourcePath);
        if (!$info) {
            return false;
        }

        $source = $this->loadImage($sourcePath);
        if (!$source) {
            return false;
        }

        $result = $this->saveImage($source, $destPath, $info['type'], $quality);
        imagedestroy($source);

        return $result;
    }

    /**
     * 이미지 회전
     *
     * @param string $sourcePath 원본 이미지 경로
     * @param string $destPath 저장 경로
     * @param float $angle 회전 각도 (시계 반대 방향)
     * @param int $quality 품질
     * @return bool
     */
    public function rotate(
        string $sourcePath,
        string $destPath,
        float $angle,
        int $quality = 85
    ): bool {
        $info = $this->getImageInfo($sourcePath);
        if (!$info) {
            return false;
        }

        // 회전한 그림을 담는 캔버스 크기 (90도면 가로·세로가 바뀐다)
        $cos = abs(cos(deg2rad($angle)));
        $sin = abs(sin(deg2rad($angle)));
        $source = $this->loadImage(
            $sourcePath,
            (int) round($info['width'] * $cos + $info['height'] * $sin),
            (int) round($info['width'] * $sin + $info['height'] * $cos)
        );
        if (!$source) {
            return false;
        }

        $bgColor = imagecolorallocatealpha($source, 0, 0, 0, 127);
        $rotated = imagerotate($source, $angle, $bgColor);

        if (!$rotated) {
            imagedestroy($source);
            return false;
        }

        imagesavealpha($rotated, true);
        $result = $this->saveImage($rotated, $destPath, $info['type'], $quality);

        imagedestroy($source);
        imagedestroy($rotated);

        return $result;
    }

    /**
     * EXIF 기반 자동 회전 (스마트폰 사진)
     *
     * @param string $sourcePath 원본 이미지 경로
     * @param string $destPath 저장 경로
     * @param int $quality 품질
     * @return bool
     */
    public function autoRotate(string $sourcePath, string $destPath, int $quality = 85): bool
    {
        if (!function_exists('exif_read_data')) {
            return copy($sourcePath, $destPath);
        }

        $exif = @exif_read_data($sourcePath);
        if (!$exif || !isset($exif['Orientation'])) {
            return copy($sourcePath, $destPath);
        }

        $angle = match ($exif['Orientation']) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return copy($sourcePath, $destPath);
        }

        return $this->rotate($sourcePath, $destPath, $angle, $quality);
    }

    /**
     * 이미지 정보 조회
     *
     * @param string $path 이미지 경로
     * @return array|null ['width', 'height', 'type', 'mime']
     */
    public function getImageInfo(string $path): ?array
    {
        if (!file_exists($path)) {
            return null;
        }

        $info = @getimagesize($path);
        if (!$info) {
            return null;
        }

        return [
            'width' => $info[0],
            'height' => $info[1],
            'type' => $info[2],
            'mime' => $info['mime'],
        ];
    }

    /**
     * 지원하는 이미지 타입인지 확인
     */
    public function isSupported(string $path): bool
    {
        $info = $this->getImageInfo($path);
        if (!$info) {
            return false;
        }

        return in_array($info['type'], $this->supportedTypes, true);
    }

    // === Private Methods ===

    /** memory_limit 를 올릴 때의 상한 */
    public const MEMORY_CEILING = 512 * 1024 * 1024;

    /** 어림에 더하는 여유분 — 파일 버퍼·압축 작업 */
    private const MEMORY_MARGIN = 16 * 1024 * 1024;

    /**
     * 이미지를 열어 결과 이미지를 만들 메모리가 있는가.
     *
     * PHP 에 포함된 GD 는 픽셀 메모리를 memory_limit 안에서 잡아, 모자라면 잡을 수 없는 치명 오류로
     * 요청 전체가 죽는다. 열기 전에 어림해 보고 모자라면 MEMORY_CEILING 까지만 memory_limit 를 올린다.
     *
     * @param int $outWidth 결과 너비 (0 이면 원본과 같은 크기)
     * @param int $outHeight 결과 높이 (0 이면 원본과 같은 크기)
     * @param bool $decodeBuffer 읽을 때 그림 전체 크기의 버퍼를 따로 쓰는 형식인지 (JPEG 는 false)
     */
    public static function ensureMemoryFor(
        int $width,
        int $height,
        int $outWidth = 0,
        int $outHeight = 0,
        bool $decodeBuffer = true
    ): bool {
        // 시스템 libgd 를 쓰는 PHP 는 픽셀 메모리가 memory_limit 에 잡히지 않는다
        if (!defined('GD_BUNDLED') || !GD_BUNDLED) {
            return true;
        }

        return self::reserveMemory(self::estimateMemory($width, $height, $outWidth, $outHeight, $decodeBuffer));
    }

    /**
     * 필요한 메모리 어림(바이트).
     *
     * 원본을 읽는 동안은 원본 캔버스 + 디코딩 버퍼(PNG·WebP 는 픽셀당 4바이트),
     * 저장할 때는 원본 캔버스 + 결과 캔버스 + 인코딩 버퍼(WebP 는 픽셀당 4바이트)가 함께 잡힌다.
     */
    public static function estimateMemory(
        int $width,
        int $height,
        int $outWidth = 0,
        int $outHeight = 0,
        bool $decodeBuffer = true
    ): int {
        $outWidth = $outWidth > 0 ? $outWidth : $width;
        $outHeight = $outHeight > 0 ? $outHeight : $height;

        $decode = $decodeBuffer ? $width * $height * 4 : 0;
        $output = self::canvasBytes($outWidth, $outHeight) + $outWidth * $outHeight * 4;

        return self::canvasBytes($width, $height) + max($decode, $output) + self::MEMORY_MARGIN;
    }

    /**
     * 트루컬러 캔버스 크기 — GD 는 한 줄(가로×4바이트)씩 메모리를 잡고, PHP 는 3KB 가 넘는 요청을
     * 4KB 단위로 올림한다. 폭 1200 이미지가 픽셀당 4바이트가 아니라 약 7바이트를 쓰는 이유다.
     */
    private static function canvasBytes(int $width, int $height): int
    {
        $row = $width * 4;
        $row = $row > 3072 ? (int) (ceil($row / 4096) * 4096) : (int) ceil($row * 1.25);

        return $row * $height;
    }

    /**
     * $bytes 를 더 쓸 수 있게 한다 — 모자라면 MEMORY_CEILING 까지 memory_limit 를 올린다.
     *
     * 뒤의 세 인자는 시험용이다(현재 한도·사용량·한도 올리기).
     */
    public static function reserveMemory(
        int $bytes,
        ?int $limit = null,
        ?int $usage = null,
        ?\Closure $raise = null
    ): bool {
        $limit ??= self::memoryLimitBytes((string) ini_get('memory_limit'));
        $target = ($usage ?? memory_get_usage(true)) + $bytes;
        if ($limit <= 0 || $target <= $limit) {
            return true; // 무제한이거나 넉넉함
        }
        if ($target > self::MEMORY_CEILING) {
            return false;
        }
        $raise ??= static fn(int $limit): bool => function_exists('ini_set')
            && @ini_set('memory_limit', (string) $limit) !== false;

        return $raise($target);
    }

    /** memory_limit 값("256M"·"1G"·"134217728")을 바이트로. 무제한("-1"·빈 값)은 0 */
    public static function memoryLimitBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $number = (int) $value;

        return match (strtoupper(substr($value, -1))) {
            'G' => $number * 1024 * 1024 * 1024,
            'M' => $number * 1024 * 1024,
            'K' => $number * 1024,
            default => $number,
        };
    }

    /**
     * 이미지 로드 — 메모리가 모자라 열 수 없으면 null
     *
     * @param int $outWidth 만들 결과의 너비 (0 이면 원본과 같은 크기) — 메모리 어림용
     * @param int $outHeight 만들 결과의 높이 (0 이면 원본과 같은 크기)
     */
    private function loadImage(string $path, int $outWidth = 0, int $outHeight = 0): ?\GdImage
    {
        $info = $this->getImageInfo($path);
        if (!$info) {
            return null;
        }
        $decodeBuffer = $info['type'] !== IMAGETYPE_JPEG;
        if (!self::ensureMemoryFor((int) $info['width'], (int) $info['height'], $outWidth, $outHeight, $decodeBuffer)) {
            return null;
        }

        return match ($info['type']) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_GIF => @imagecreatefromgif($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
            default => null,
        } ?: null;
    }

    /**
     * 이미지 저장
     */
    private function saveImage(\GdImage $image, string $path, int $type, int $quality): bool
    {
        // 디렉토리 생성
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return match ($type) {
            IMAGETYPE_JPEG => imagejpeg($image, $path, $quality),
            IMAGETYPE_PNG => imagepng($image, $path, (int) (9 - ($quality / 100 * 9))),
            IMAGETYPE_GIF => imagegif($image, $path),
            IMAGETYPE_WEBP => imagewebp($image, $path, $quality),
            default => false,
        };
    }

    /**
     * 투명도 유지 설정
     */
    private function preserveTransparency(\GdImage $image, int $type): void
    {
        if ($type === IMAGETYPE_PNG || $type === IMAGETYPE_GIF || $type === IMAGETYPE_WEBP) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
            // 새로 만든 빈 캔버스라 결과는 imagefill 과 같고, 큰 이미지에서 작업용 메모리를 따로 쓰지 않는다
            imagefilledrectangle($image, 0, 0, imagesx($image) - 1, imagesy($image) - 1, $transparent);
        }
    }

    /**
     * 워터마크 위치 계산
     */
    private function calculateWatermarkPosition(
        int $srcWidth,
        int $srcHeight,
        int $wmWidth,
        int $wmHeight,
        string $position,
        int $padding
    ): array {
        return match ($position) {
            'top-left' => [$padding, $padding],
            'top-right' => [$srcWidth - $wmWidth - $padding, $padding],
            'bottom-left' => [$padding, $srcHeight - $wmHeight - $padding],
            'bottom-right' => [$srcWidth - $wmWidth - $padding, $srcHeight - $wmHeight - $padding],
            'center' => [
                (int) (($srcWidth - $wmWidth) / 2),
                (int) (($srcHeight - $wmHeight) / 2),
            ],
            default => [$srcWidth - $wmWidth - $padding, $srcHeight - $wmHeight - $padding],
        };
    }
}
