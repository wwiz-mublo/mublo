<?php
declare(strict_types=1);

namespace Mublo\Plugin\PayApp;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Plugin\PayApp\Policy\PayAppPolicyFactProvider;
use Mublo\Contract\Payment\PaymentGatewayInterface;
use Mublo\Core\Context\Context;
use Mublo\Core\Container\DependencyContainer;
use Mublo\Core\Event\EventDispatcher;
use Mublo\Core\Extension\ExtensionProviderInterface;
use Mublo\Core\Extension\InstallableExtensionInterface;
use Mublo\Core\Extension\MigrationRunner;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Infrastructure\Database\Database;
use Mublo\Plugin\PayApp\Repository\PayAppConfigRepository;
use Mublo\Plugin\PayApp\Service\PayAppConfigService;
use Mublo\Plugin\PayApp\Service\PayAppFeedbackService;

class PayAppProvider implements ExtensionProviderInterface, InstallableExtensionInterface
{
    public function install(DependencyContainer $container, Context $context): void
    {
        $runner = $container->get(MigrationRunner::class);
        $runner->run('plugin', 'PayApp', MUBLO_PLUGIN_PATH . '/PayApp/database/migrations');
    }

    public function uninstall(DependencyContainer $container, Context $context): void
    {
        // 설정 데이터 유지 (재활성화 시 복원)
    }

    public function register(DependencyContainer $container): void
    {
        $container->singleton(PayAppConfigRepository::class, fn($c) =>
            new PayAppConfigRepository($c->get(Database::class))
        );

        $container->singleton(PayAppConfigService::class, fn($c) =>
            new PayAppConfigService(
                $c->get(PayAppConfigRepository::class),
                $c->get(\Mublo\Core\Crypto\EncryptionService::class)
            )
        );

        $container->singleton(PayAppFeedbackService::class, fn($c) =>
            new PayAppFeedbackService(
                $c->get(PayAppConfigService::class),
                $c->get(ContractRegistry::class),
                fn(int $domainId) => new PayAppGateway($c->get(PayAppConfigService::class), $domainId)
            )
        );
    }

    public function boot(DependencyContainer $container, Context $context): void
    {
        // PG 콜백 CSRF 예외 등록
        if ($container->has(\Mublo\Core\Middleware\CsrfMiddleware::class)) {
            $container->get(\Mublo\Core\Middleware\CsrfMiddleware::class)
                ->addExcludePath('/pay-app/callback/');
        }

        $eventDispatcher = $container->get(EventDispatcher::class);
        $eventDispatcher->addSubscriber(new AdminMenuSubscriber());

        try {
            $registry = $container->get(ContractRegistry::class);
            $configService = $container->get(PayAppConfigService::class);
            $domainId = $context->getDomainId() ?? 1;

            $registry->register(
                PaymentGatewayInterface::class,
                PayAppGateway::PG_KEY,
                fn() => new PayAppGateway($configService, $domainId),
                [
                    'label'       => '페이앱',
                    'icon'        => 'bi-credit-card',
                    'description' => '카드/휴대폰/간편결제/계좌이체',
                ]
            );
        } catch (\Throwable $e) {
            error_log('[PayApp] boot registration FAILED: ' . $e->getMessage());
        }

        // 처리방침 표준 초안의 위탁 항목 — 연동 값이 갖춰진 도메인에서만 적는다.
        $container->get(ContractRegistry::class)->register(
            PolicyFactProviderInterface::class,
            'payapp',
            fn() => new PayAppPolicyFactProvider($container->get(PayAppConfigService::class)),
        );
    }
}
