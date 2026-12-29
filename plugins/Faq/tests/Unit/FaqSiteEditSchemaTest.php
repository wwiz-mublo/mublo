<?php
declare(strict_types=1);

namespace Tests\Faq\Unit;

use Mublo\Contract\Block\BlockContentCacheInvalidatorInterface;
use Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface;
use Mublo\Core\Block\BlockRegistry;
use Mublo\Core\Container\DependencyContainer;
use Mublo\Core\Context\Context;
use Mublo\Core\Event\EventDispatcher;
use Mublo\Core\Http\Request;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Infrastructure\Database\Database;
use Mublo\Plugin\Faq\Block\FaqItemsProvider;
use Mublo\Plugin\Faq\FaqProvider;
use PHPUnit\Framework\TestCase;

/** 사이트 편집 FAQ 칸 — 관리자 블록 설정 화면처럼 분류를 고르고, 비우면 전체 분류다. */
final class FaqSiteEditSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        BlockRegistry::reset();
        DependencyContainer::resetInstance();
    }

    protected function tearDown(): void
    {
        BlockRegistry::reset();
        DependencyContainer::resetInstance();
    }

    public function testRegistersFaqCategoriesAndAllowsAnEmptySelection(): void
    {
        $container = DependencyContainer::getInstance();
        $container->set(Database::class, $this->createMock(Database::class));
        $container->set(EventDispatcher::class, new EventDispatcher());
        $container->set(ContractRegistry::class, $registry = new ContractRegistry());
        $container->set(BlockContentCacheInvalidatorInterface::class, $this->createMock(BlockContentCacheInvalidatorInterface::class));

        $provider = new FaqProvider();
        $provider->register($container);
        $items = $this->createMock(FaqItemsProvider::class);
        $items->method('getItems')->willReturn([['id' => 'delivery', 'label' => '배송']]);
        $container->set(FaqItemsProvider::class, $items);
        $provider->boot($container, new Context(new Request('GET', '/')));

        $schema = $registry->get(SiteEditorContentSchemaInterface::class, 'faq');
        self::assertInstanceOf(SiteEditorContentSchemaInterface::class, $schema);
        self::assertSame(0, $schema->describe(3, 'faq')['items']['min']);
        self::assertSame(['delivery'], $schema->normalizeItems(3, 'faq', ['delivery']));
    }
}
