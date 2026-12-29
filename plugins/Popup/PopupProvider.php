<?php
declare(strict_types=1);

namespace Mublo\Plugin\Popup;

use Mublo\Contract\DataResetResult;
use Mublo\Contract\DataResettableInterface;
use Mublo\Core\Container\DependencyContainer;
use Mublo\Core\Context\Context;
use Mublo\Core\Event\EventDispatcher;
use Mublo\Core\Extension\ExtensionProviderInterface;
use Mublo\Core\Extension\MigrationRunner;
use Mublo\Infrastructure\Database\Database;
use Mublo\Plugin\Popup\Controller\PopupController;
use Mublo\Plugin\Popup\Repository\PopupConfigRepository;
use Mublo\Plugin\Popup\Repository\PopupRepository;
use Mublo\Plugin\Popup\Service\PopupService;
use Mublo\Plugin\Popup\Service\PopupDataResetter;

use Mublo\Contract\Site\SiteMutationRecorderInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorSnapshotSectionInterface;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Plugin\Popup\SiteEditor\PopupPreviewOverlay;
use Mublo\Plugin\Popup\SiteEditor\PopupSiteEditHandler;
use Mublo\Plugin\Popup\SiteEditor\PopupSiteEditRestoreHandler;
use Mublo\Plugin\Popup\SiteEditor\PopupSiteEditSnapshot;

class PopupProvider implements ExtensionProviderInterface, DataResettableInterface
{
    private PopupDataResetter $dataResetter;

    public function register(DependencyContainer $container): void
    {
        $container->singleton(PopupDataResetter::class, fn(DependencyContainer $c) =>
            new PopupDataResetter($c->get(Database::class))
        );
        $container->singleton(PopupRepository::class, fn(DependencyContainer $c) =>
            new PopupRepository($c->get(Database::class))
        );

        $container->singleton(PopupConfigRepository::class, fn(DependencyContainer $c) =>
            new PopupConfigRepository($c->get(Database::class))
        );

        // 사이트 편집 미리보기 — 미리보기 요청에서만 채워지고, 채워지면 프런트 팝업 목록이 미리보기 상태를 본다.
        $container->singleton(PopupPreviewOverlay::class, fn(DependencyContainer $c) =>
            new PopupPreviewOverlay($c->get(PopupRepository::class))
        );

        // 저장은 사이트 변경 기록에 남는다(관리자 화면·사이트 편집 공통).
        $container->singleton(PopupService::class, fn(DependencyContainer $c) =>
            new PopupService(
                $c->get(PopupRepository::class),
                $c->get(PopupConfigRepository::class),
                $c->has(SiteMutationRecorderInterface::class) ? $c->get(SiteMutationRecorderInterface::class) : null,
                $c->get(PopupPreviewOverlay::class)
            )
        );

        $container->singleton(PopupController::class, function (DependencyContainer $c) {
            return new PopupController(
                $c->get(PopupService::class),
                $c->get(MigrationRunner::class)
            );
        });
    }

    public function boot(DependencyContainer $container, Context $context): void
    {
        $this->dataResetter = $container->get(PopupDataResetter::class);
        $eventDispatcher = $container->get(EventDispatcher::class);
        $eventDispatcher->addSubscriber(new AdminMenuSubscriber());
        $eventDispatcher->addSubscriber(new FrontRenderSubscriber(
            $container->get(PopupService::class),
            $container->get(\Mublo\Core\Rendering\FrontViewRuntime::class)
        ));

        // 사이트 편집 도구(popup.add·popup.update)·되돌리기·스냅샷 요약·미리보기.
        // Closure = 지연 생성. 사이트 편집 요청이 아니면 만들어지지 않는다.
        $contracts = $container->get(ContractRegistry::class);
        $contracts->register(
            SiteEditorOperationHandlerInterface::class,
            'popup',
            fn(): PopupSiteEditHandler => new PopupSiteEditHandler(
                $container->get(PopupService::class),
                $container->get(PopupRepository::class)
            )
        );
        $contracts->register(
            SiteEditorResourceRestoreHandlerInterface::class,
            'popup',
            fn(): PopupSiteEditRestoreHandler => new PopupSiteEditRestoreHandler(
                $container->get(PopupService::class),
                $container->get(PopupRepository::class)
            )
        );
        $contracts->register(
            SiteEditorSnapshotSectionInterface::class,
            'popup',
            fn(): PopupSiteEditSnapshot => new PopupSiteEditSnapshot($container->get(PopupRepository::class))
        );
        $contracts->register(
            SiteEditorPreviewOverlayInterface::class,
            'popup',
            fn(): PopupPreviewOverlay => $container->get(PopupPreviewOverlay::class)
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
}
