<?php
declare(strict_types=1);

namespace Tests\Feature\Wiring;

use Mublo\Core\Container\DependencyContainer;
use Mublo\Core\Context\Context;
use Mublo\Core\Extension\ExtensionManager;
use Mublo\Core\Http\Request;
use Mublo\Core\Provider\ServiceProvider;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Infrastructure\Database\Database;
use Mublo\Service\SiteEditor\SiteEditEngine;
use PDO;
use PHPUnit\Framework\TestCase;

/** 사이트 편집 엔진이 코어 컨테이너에서 같은 DB·레지스트리로 생성되는지 확인한다(DB 연결 없음). */
final class SiteEditEngineWiringTest extends TestCase
{
    protected function tearDown(): void
    {
        DependencyContainer::resetInstance();
        parent::tearDown();
    }

    public function testEngineResolvesWithSharedDatabaseAndRegistry(): void
    {
        DependencyContainer::resetInstance();
        $container = DependencyContainer::getInstance();
        (new ServiceProvider())->register($container);
        $container->set(Context::class, new Context(new Request('GET', '/')));
        $container->singleton(ExtensionManager::class, fn () => new ExtensionManager($container, null));
        $database = new Database($this->createMock(PDO::class));
        $container->set(Database::class, $database);

        $engine = $container->get(SiteEditEngine::class);

        $this->assertInstanceOf(SiteEditEngine::class, $engine);
        $db = (new \ReflectionProperty(SiteEditEngine::class, 'db'))->getValue($engine);
        $this->assertSame($database, $db, '엔진과 저장 경로가 같은 연결을 써야 한 트랜잭션으로 묶인다');
        $changeSets = (new \ReflectionProperty(SiteEditEngine::class, 'changeSets'))->getValue($engine);
        $this->assertSame($database, (new \ReflectionProperty($changeSets, 'db'))->getValue($changeSets));
        $handlers = (new \ReflectionProperty(SiteEditEngine::class, 'handlers'))->getValue($engine);
        $registry = (new \ReflectionProperty($handlers, 'registry'))->getValue($handlers);
        $this->assertSame($container->get(ContractRegistry::class), $registry, '패키지가 등록한 도구를 찾으려면 코어 레지스트리를 받아야 한다');
        $block = (new \ReflectionProperty($handlers, 'coreHandlers'))->getValue($handlers)[0];
        $columns = (new \ReflectionProperty($block, 'columns'))->getValue($block);
        $this->assertNotNull((new \ReflectionProperty($columns, 'htmlDraft'))->getValue($columns), 'html 칸 정화 규칙이 주입돼야 한다');
        $this->assertNotNull((new \ReflectionProperty($columns, 'registry'))->getValue($columns), '콘텐츠 규격 레지스트리가 주입돼야 한다');
    }
}
