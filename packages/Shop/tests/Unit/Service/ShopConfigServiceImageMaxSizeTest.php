<?php
/**
 * packages/Shop/tests/Unit/Service/ShopConfigServiceImageMaxSizeTest.php
 *
 * 쇼핑몰 이미지(상품·분류 안내·기획전·구매후기) 한 장 최대 크기 설정 회귀 테스트
 *
 * - 마이그레이션 전이거나 설정 행이 없으면 기본 10MB
 * - 관리자가 정한 값을 업로드 한도(bytes)로 쓴다
 * - 저장 값은 1~100MB 정수로 맞춘다
 */

namespace Tests\Shop\Unit\Service;

use Mublo\Packages\Shop\Repository\ShopConfigRepository;
use Mublo\Packages\Shop\Service\ShopConfigService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Shop\TestCase;

class ShopConfigServiceImageMaxSizeTest extends TestCase
{
    /** 저장소로 넘어간 데이터 */
    private array $saved = [];

    private function service(?array $storedConfig): ShopConfigService
    {
        $repository = $this->createMock(ShopConfigRepository::class);
        $repository->method('getConfig')->willReturn($storedConfig);
        $repository->method('saveConfig')->willReturnCallback(function (int $domainId, array $data) {
            $this->saved = $data;
            return true;
        });

        return new ShopConfigService($repository);
    }

    public function testDefaultsTo10MbWithoutConfigRow(): void
    {
        $service = $this->service(null);

        $this->assertSame(10, $service->getImageMaxSizeMb(1));
        $this->assertSame(10 * 1024 * 1024, $service->getImageMaxBytes(1));
    }

    public function testDefaultsTo10MbBeforeMigrationAddsColumn(): void
    {
        // 045 마이그레이션 전 설정 행에는 image_max_size_mb 컬럼이 없다
        $service = $this->service(['domain_id' => 1, 'title' => '몰']);

        $this->assertSame(10 * 1024 * 1024, $service->getImageMaxBytes(1));
    }

    public function testUsesAdminValue(): void
    {
        $service = $this->service(['domain_id' => 1, 'image_max_size_mb' => 15]);

        $this->assertSame(15, $service->getImageMaxSizeMb(1));
        $this->assertSame(15 * 1024 * 1024, $service->getImageMaxBytes(1));
    }

    public function testSavedValueIsKeptAsInteger(): void
    {
        $result = $this->service(null)->saveConfig(1, ['image_max_size_mb' => '20']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(20, $this->saved['image_max_size_mb']);
    }

    #[DataProvider('outOfRangeProvider')]
    public function testSavedValueIsClampedToAllowedRange(mixed $input, int $expected): void
    {
        $this->service(null)->saveConfig(1, ['image_max_size_mb' => $input]);

        $this->assertSame($expected, $this->saved['image_max_size_mb']);
    }

    public static function outOfRangeProvider(): array
    {
        return [
            '0 은 최소 1MB' => ['0', 1],
            '음수는 최소 1MB' => ['-5', 1],
            '상한 초과는 100MB' => ['500', 100],
            '숫자가 아니면 기본 10MB' => ['abc', 10],
        ];
    }
}
