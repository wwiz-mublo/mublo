<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect;

use Mublo\Contract\Auth\AuthContextInterface;
use Mublo\Contract\DataResetResult;
use Mublo\Contract\DataResettableInterface;
use Mublo\Contract\Security\SensitiveValueCodecInterface;
use Mublo\Contract\SiteEditor\SiteEditorClientAuthenticatorInterface;
use Mublo\Core\Container\DependencyContainer;
use Mublo\Core\Context\Context;
use Mublo\Core\Event\EventDispatcher;
use Mublo\Core\Extension\ExtensionProviderInterface;
use Mublo\Core\Extension\InstallableExtensionInterface;
use Mublo\Core\Extension\MigrationRunner;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Infrastructure\Database\Database;
use Mublo\Plugin\AppConnect\Controller\Admin\ClientsController;
use Mublo\Plugin\AppConnect\Repository\AppClientRepository;
use Mublo\Plugin\AppConnect\Service\AppAuthenticator;
use Mublo\Plugin\AppConnect\Service\AppClientDataResetter;
use Mublo\Plugin\AppConnect\Service\AppClientService;
use Mublo\Plugin\AppConnect\Service\SiteEditorAdapter;

class AppConnectProvider implements ExtensionProviderInterface, InstallableExtensionInterface, DataResettableInterface
{
    private AppClientDataResetter $dataResetter;

    public function install(DependencyContainer $container, Context $context): void
    {
        $container->get(MigrationRunner::class)
            ->run('plugin', 'AppConnect', MUBLO_PLUGIN_PATH . '/AppConnect/database/migrations');
    }

    public function uninstall(DependencyContainer $container, Context $context): void
    {
        // 등록한 앱은 남긴다. 꺼져 있는 동안 계약이 바인딩되지 않아 앱 요청은 모두 거절된다.
    }

    public function register(DependencyContainer $container): void
    {
        $container->singleton(AppClientRepository::class, fn ($c) => new AppClientRepository($c->get(Database::class)));
        $container->singleton(AppClientService::class, fn ($c) => new AppClientService(
            $c->get(AppClientRepository::class),
            $c->get(SensitiveValueCodecInterface::class)
        ));
        $container->singleton(AppAuthenticator::class, fn ($c) => new AppAuthenticator(
            $c->get(AppClientRepository::class),
            $c->get(SensitiveValueCodecInterface::class)
        ));
        $container->singleton(AppClientDataResetter::class, fn ($c) => new AppClientDataResetter(
            $c->get(AppClientRepository::class)
        ));
        $container->singleton(ClientsController::class, fn ($c) => new ClientsController(
            $c->get(AppClientService::class),
            $c->get(AuthContextInterface::class)
        ));
    }

    public function boot(DependencyContainer $container, Context $context): void
    {
        $this->dataResetter = $container->get(AppClientDataResetter::class);
        $container->get(EventDispatcher::class)->addSubscriber(new AdminMenuSubscriber());
        $container->get(ContractRegistry::class)->bind(
            SiteEditorClientAuthenticatorInterface::class,
            fn () => new SiteEditorAdapter($container->get(AppAuthenticator::class))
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
