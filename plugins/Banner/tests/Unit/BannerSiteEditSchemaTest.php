<?php
declare(strict_types=1);

namespace Tests\Banner\Unit;

use Mublo\Contract\Block\BlockContentCacheInvalidatorInterface;
use Mublo\Contract\SiteEditor\SiteEditorContentRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface;
use Mublo\Core\Block\BlockRegistry;
use Mublo\Core\Container\DependencyContainer;
use Mublo\Core\Context\Context;
use Mublo\Core\Event\EventDispatcher;
use Mublo\Core\Http\Request;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Infrastructure\Database\Database;
use Mublo\Plugin\Banner\BannerProvider;
use Mublo\Plugin\Banner\Service\BannerService;
use PHPUnit\Framework\TestCase;

/** 사이트 편집 배너 칸 — 관리자 블록 설정 화면처럼 활성 배너를 id 로 고른다. */
final class BannerSiteEditSchemaTest extends TestCase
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

    public function testRegistersBannerItemsFromTheActiveBanners(): void
    {
        $container = DependencyContainer::getInstance();
        $container->set(Database::class, $this->createMock(Database::class));
        $container->set(EventDispatcher::class, new EventDispatcher());
        $container->set(ContractRegistry::class, $registry = new ContractRegistry());
        $container->set(BlockContentCacheInvalidatorInterface::class, $this->createMock(BlockContentCacheInvalidatorInterface::class));

        $provider = new BannerProvider();
        $provider->register($container);
        $banners = $this->createMock(BannerService::class);
        $banners->method('getListForBlock')->with(3)->willReturn([
            ['id' => '4', 'label' => '여름 세일', 'pc_image_url' => '/a.jpg', 'mo_image_url' => '', 'link_url' => '', 'link_target' => '_self', 'extras' => null],
        ]);
        $container->set(BannerService::class, $banners);
        $provider->boot($container, new Context(new Request('GET', '/')));

        $schema = $registry->get(SiteEditorContentSchemaInterface::class, 'banner');
        self::assertInstanceOf(SiteEditorContentSchemaInterface::class, $schema);
        self::assertTrue($schema->supports('banner'));
        self::assertSame([['id' => '4', 'label' => '여름 세일']], $schema->itemCandidates(3, 'banner', null, 10));
        self::assertSame(['4'], $schema->normalizeItems(3, 'banner', ['4']));

        $this->expectException(SiteEditorContentRejectedException::class);
        $schema->normalizeItems(3, 'banner', ['5']);
    }
}
