<?php
declare(strict_types=1);

namespace Tests\Unit\Service\Block;

use Mublo\Core\Container\DependencyContainer;
use Mublo\Entity\Block\BlockRow;
use Mublo\Infrastructure\Cache\CacheInterface;
use Mublo\Repository\Block\BlockColumnRepository;
use Mublo\Repository\Block\BlockRowRepository;
use Mublo\Service\Block\BlockRenderService;
use PHPUnit\Framework\TestCase;

/**
 * 편집 미리보기(?_editor=1)로 그린 화면(빈 칸 안내 포함)이 손님 화면 캐시에 섞이지 않는다
 */
final class BlockEditorPreviewCacheTest extends TestCase
{
    private array $savedGet;
    private array $savedSession;
    private ?string $savedDebug;

    protected function setUp(): void
    {
        $this->savedGet = $_GET;
        $this->savedSession = $_SESSION ?? [];
        $this->savedDebug = $_ENV['APP_DEBUG'] ?? null;
        $_ENV['APP_DEBUG'] = 'false';
    }

    protected function tearDown(): void
    {
        $_GET = $this->savedGet;
        $_SESSION = $this->savedSession;
        if ($this->savedDebug === null) {
            unset($_ENV['APP_DEBUG']);
        } else {
            $_ENV['APP_DEBUG'] = $this->savedDebug;
        }
    }

    public function testEditorPreviewNeitherReadsNorWritesCache(): void
    {
        $_GET['_editor'] = '1';
        $_SESSION['auth_user'] = ['member_id' => 1];
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::never())->method('get');
        $cache->expects(self::never())->method('set');

        $this->service($cache)->renderPosition(1, 'index');
    }

    public function testGuestWithEditorQueryStillUsesCache(): void
    {
        $_GET['_editor'] = '1';
        $_SESSION = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::atLeastOnce())->method('get')->willReturn(null);

        $this->service($cache)->renderPosition(1, 'index');
    }

    private function service(CacheInterface $cache): BlockRenderService
    {
        $rows = $this->createMock(BlockRowRepository::class);
        $rows->method('findByPosition')->willReturn([BlockRow::fromArray(['row_id' => 5, 'domain_id' => 1, 'is_active' => 1])]);
        $columns = $this->createMock(BlockColumnRepository::class);
        $columns->method('findByRow')->willReturn([]);

        return new BlockRenderService($rows, $columns, $cache, $this->createMock(DependencyContainer::class));
    }
}
