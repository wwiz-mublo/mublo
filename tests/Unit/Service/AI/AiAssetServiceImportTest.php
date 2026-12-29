<?php
declare(strict_types=1);

namespace Tests\Unit\Service\AI;

use Mublo\Infrastructure\Storage\SecureFileService;
use Mublo\Repository\AI\AiAssetRepository;
use Mublo\Service\AI\AiAssetPolicy;
use Mublo\Service\AI\AiAssetService;
use Mublo\Service\AI\DocumentTextExtractor;
use PHPUnit\Framework\TestCase;

/** importImage — 외부 편집 앱이 원본 바이트로 올리는 이미지 자료, listImages — 이미지 자료 목록 */
final class AiAssetServiceImportTest extends TestCase
{
    private string $dir;
    /** @var list<array<string, mixed>> */
    private array $rows = [];
    private AiAssetService $service;

    protected function setUp(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD 가 필요합니다.');
        }
        $this->dir = sys_get_temp_dir() . '/mublo-ai-import-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0755, true);

        $repository = $this->createMock(AiAssetRepository::class);
        $repository->method('findByHash')->willReturnCallback(fn (int $domainId, string $sha): ?array => array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => $row['domain_id'] === $domainId && $row['sha256'] === $sha
        ))[0] ?? null);
        $repository->method('create')->willReturnCallback(function (array $data): int {
            $this->rows[] = $data + ['asset_id' => count($this->rows) + 1, 'created_at' => '2026-12-29 10:00:00'];
            return count($this->rows);
        });
        $repository->method('find')->willReturnCallback(fn (int $domainId, int $id): ?array => $this->rows[$id - 1] ?? null);
        $repository->method('listByDomain')->willReturnCallback(fn (): array => array_reverse($this->rows));

        $this->service = new AiAssetService(
            $repository,
            new AiAssetPolicy(),
            $this->createMock(DocumentTextExtractor::class),
            new SecureFileService($this->dir, 'test-secret')
        );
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

    public function testImageIsStoredPrivatelyAndTheSameBytesAreNotStoredTwice(): void
    {
        $png = $this->png(120, 80);

        $first = $this->service->importImage($png, 'C:\\temp\\로고.png', 7);
        $second = $this->service->importImage($png, 'other.png', 7);

        $this->assertFalse($first['duplicate']);
        $this->assertTrue($second['duplicate']);
        $this->assertSame($first['asset_id'], $second['asset_id']);
        $this->assertCount(1, $this->rows);
        $row = $this->rows[0];
        $this->assertSame(['image', '로고', '로고.png', 'image/png'], [$row['kind'], $row['title'], $row['original_name'], $row['mime_type']]);
        $this->assertMatchesRegularExpression('#^D7/ai-assets/[0-9a-f]{16}/[0-9a-f]{32}\.png$#', $row['storage_path']);
        $this->assertSame($png, file_get_contents($this->dir . '/' . $row['storage_path']));
        $this->assertSame(['width' => 120, 'height' => 80], json_decode($row['metadata_json'], true));
    }

    public function testNamesSizesAndContentsAreChecked(): void
    {
        $png = $this->png(10, 10);
        foreach ([
            [$png, ''],
            [$png, 'logo.svg'],
            [$png, 'logo'],
            [$png, str_repeat('가', 200) . '.png'],
            ['', 'logo.png'],
            ['<svg xmlns="http://www.w3.org/2000/svg"/>', 'logo.png'],
            [$png, 'logo.jpg'],
        ] as [$bytes, $name]) {
            try {
                $this->service->importImage($bytes, $name, 7);
                $this->fail("거절되어야 합니다: {$name}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->rows);
    }

    public function testListImagesSkipsDocumentsAndReportsSize(): void
    {
        $this->service->importImage($this->png(300, 200), 'a.png', 7);
        $this->rows[] = ['asset_id' => 2, 'domain_id' => 7, 'kind' => 'document', 'title' => '문서', 'sha256' => 'x'];
        $this->service->importImage($this->png(64, 64), 'b.png', 7);

        $images = $this->service->listImages(7);

        $this->assertSame([3, 1], array_column($images, 'asset_id'));
        $this->assertSame(['b', 64, 64], [$images[0]['title'], $images[0]['width'], $images[0]['height']]);
        $this->assertCount(1, $this->service->listImages(7, 1));
    }

    public function testFindImagesKeepsTheGivenOrderAndSkipsOthers(): void
    {
        $a = $this->service->importImage($this->png(10, 10), 'a.png', 7)['asset_id'];
        $this->rows[] = ['asset_id' => 2, 'domain_id' => 7, 'kind' => 'document', 'title' => '문서', 'sha256' => 'x'];
        $b = $this->service->importImage($this->png(20, 20), 'b.png', 7)['asset_id'];

        $this->assertSame([$b, $a], array_column($this->service->findImages(7, [$b, 2, 99, $a, $b]), 'asset_id'));
    }

    private function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 40, 120, 200));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }
}
