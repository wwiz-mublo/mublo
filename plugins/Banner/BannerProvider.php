<?php
declare(strict_types=1);
namespace Mublo\Plugin\Banner;

use Mublo\Contract\DataResetResult;
use Mublo\Contract\Block\BlockContentCacheInvalidatorInterface;
use Mublo\Core\Block\BlockRegistry;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Contract\SiteEditor\ListItemsContentSchema;
use Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface;
use Mublo\Contract\DataResettableInterface;
use Mublo\Contract\DataResetFilesystemInterface;
use Mublo\Core\Extension\ExtensionProviderInterface;
use Mublo\Core\Extension\MigrationRunner;
use Mublo\Core\Container\DependencyContainer;
use Mublo\Core\Context\Context;
use Mublo\Core\Event\EventDispatcher;
use Mublo\Enum\Block\BlockContentKind;
use Mublo\Core\Rendering\AssetManager;
use Mublo\Infrastructure\Database\Database;
use Mublo\Infrastructure\Storage\FileUploader;
use Mublo\Plugin\Banner\Block\BannerConfigForm;
use Mublo\Plugin\Banner\Block\BannerRenderer;
use Mublo\Plugin\Banner\Controller\BannerController;
use Mublo\Plugin\Banner\Repository\BannerRepository;
use Mublo\Plugin\Banner\Service\BannerService;
use Mublo\Plugin\Banner\Service\BannerDataResetter;
use Mublo\Plugin\Banner\Subscriber\BannerBlockCacheSubscriber;
use Mublo\Plugin\Banner\SiteEditor\BannerPreviewOverlay;
use Mublo\Contract\SiteEditor\SiteImagePublisherInterface;
use Mublo\Plugin\Banner\SiteEditor\BannerSiteEditHandler;
use Mublo\Plugin\Banner\SiteEditor\BannerSiteEditRestoreHandler;
use Mublo\Plugin\Banner\SiteEditor\BannerSiteEditSnapshot;
use Mublo\Contract\Site\SiteMutationRecorderInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorSnapshotSectionInterface;

/**
 * BannerProvider
 *
 * 배너 플러그인 Provider
 */
class BannerProvider implements ExtensionProviderInterface, DataResettableInterface, DataResetFilesystemInterface
{
    private BannerDataResetter $dataResetter;

    public function register(DependencyContainer $container): void
    {
        $container->singleton(BannerDataResetter::class, fn($c) =>
            new BannerDataResetter($c->get(Database::class))
        );
        // Repository
        $container->singleton(BannerRepository::class, function ($c) {
            return new BannerRepository($c->get(Database::class));
        });

        // 사이트 편집 미리보기 — 미리보기 요청에서만 채워지고, 채워지면 배너 블록이 미리보기 값을 본다.
        $container->singleton(BannerPreviewOverlay::class, fn($c) =>
            new BannerPreviewOverlay($c->get(BannerRepository::class))
        );

        // Service — 저장은 사이트 변경 기록에 남는다(관리자 화면·사이트 편집 공통).
        $container->singleton(BannerService::class, function ($c) {
            return new BannerService(
                $c->get(BannerRepository::class),
                $c->get(EventDispatcher::class),
                $c->has(SiteMutationRecorderInterface::class) ? $c->get(SiteMutationRecorderInterface::class) : null,
                $c->get(BannerPreviewOverlay::class)
            );
        });

        // Controller
        $container->singleton(BannerController::class, function ($c) {
            return new BannerController(
                $c->get(BannerService::class),
                $c->get(MigrationRunner::class),
                $c->get(FileUploader::class),
                $c->get(EventDispatcher::class)
            );
        });

        // Block
        $container->singleton(BannerRenderer::class, function ($c) {
            $renderer = new BannerRenderer(
                $c->get(BannerService::class),
                $c->get(EventDispatcher::class)
            );
            $renderer->assetManager = $c->get(AssetManager::class);
            return $renderer;
        });

        $container->singleton(BannerConfigForm::class, function () {
            return new BannerConfigForm();
        });

    }

    public function boot(DependencyContainer $container, Context $context): void
    {
        $this->dataResetter = $container->get(BannerDataResetter::class);
        $eventDispatcher = $container->get(EventDispatcher::class);

        // 관리자 메뉴 구독자 등록
        $eventDispatcher->addSubscriber(new AdminMenuSubscriber());
        $eventDispatcher->addSubscriber(new BannerBlockCacheSubscriber(
            $container->get(BlockContentCacheInvalidatorInterface::class)
        ));

        // 블록 콘텐츠 타입 등록
        BlockRegistry::registerContentType(
            type: 'banner',
            kind: BlockContentKind::PLUGIN->value,
            title: '배너',
            rendererClass: BannerRenderer::class,
            configFormClass: BannerConfigForm::class,
            options: [
                'icon' => 'bi-images',
                'capabilities' => BlockRegistry::capabilities(
                    skin: true, items: true, count: true, style: true, aos: true, customConfig: true,
                ),
                'skinBasePath' => MUBLO_PLUGIN_PATH . '/Banner/views/Block',
                'hasItems' => true,
                'hasStyle' => true,
                // 배너 아이템은 이 도메인에 업로드된 이미지를 가리킨다. 블록 킷으로
                // 다른 도메인·설치에 옮기면 깨진 이미지만 남으므로 담지 않는다.
                'kitPortable' => false,
                'adminScript' => '/serve/plugin/Banner/assets/js/block-banner.js',
                'adminScriptInit' => 'MubloBlockBanner',
            ]
        );

        // 사이트 편집의 블록 칸 규격 — 관리자 블록 설정 화면(block-banner.js)처럼 활성 배너를 id 로 고른다.
        // Closure = 지연 생성. 사이트 편집 요청이 아니면 만들어지지 않는다.
        $container->get(ContractRegistry::class)->register(
            SiteEditorContentSchemaInterface::class,
            'banner',
            fn(): ListItemsContentSchema => new ListItemsContentSchema(
                ['banner'],
                fn(int $domainId): array => array_map(
                    static fn(array $banner): array => ['id' => $banner['id'], 'label' => (string) $banner['label']],
                    $container->get(BannerService::class)->getListForBlock($domainId)
                ),
                1,
                '여러 개를 고르면 스킨이 차례로(슬라이드 등) 보여 준다. 기간이 지난 배너는 화면에 나오지 않는다.'
            )
        );

        // 사이트 편집 도구(banner.add·banner.update)·되돌리기·스냅샷 요약·미리보기.
        // Closure = 지연 생성. 사이트 편집 요청이 아니면 만들어지지 않는다.
        $contracts = $container->get(ContractRegistry::class);
        $contracts->register(
            SiteEditorOperationHandlerInterface::class,
            'banner',
            fn(): BannerSiteEditHandler => new BannerSiteEditHandler(
                $container->get(BannerService::class),
                $container->get(BannerRepository::class),
                // 코어 계약 — 없으면 banner.add 를 내놓지 않는다.
                $container->has(SiteImagePublisherInterface::class) ? $container->get(SiteImagePublisherInterface::class) : null
            )
        );
        $contracts->register(
            SiteEditorResourceRestoreHandlerInterface::class,
            'banner',
            fn(): BannerSiteEditRestoreHandler => new BannerSiteEditRestoreHandler(
                $container->get(BannerService::class),
                $container->get(BannerRepository::class)
            )
        );
        $contracts->register(
            SiteEditorSnapshotSectionInterface::class,
            'banner',
            fn(): BannerSiteEditSnapshot => new BannerSiteEditSnapshot($container->get(BannerRepository::class))
        );
        $contracts->register(
            SiteEditorPreviewOverlayInterface::class,
            'banner',
            fn(): BannerPreviewOverlay => $container->get(BannerPreviewOverlay::class)
        );

    }

    public function getResetCategories(): array
    {
        return $this->dataResetter->getResetCategories();
    }

    public function reset(string $category, int $domainId): DataResetResult
    {
        return $this->dataResetter->reset($category, $domainId);
    }

    public function resetFiles(string $category, int $domainId): int
    {
        return $this->dataResetter->resetFiles($category, $domainId);
    }
}
