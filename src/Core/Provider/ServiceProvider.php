<?php
declare(strict_types=1);

namespace Mublo\Core\Provider;

use Mublo\Core\ConfigFile;
use Mublo\Core\Container\DependencyContainer;
use Mublo\Core\App\Router;
use Mublo\Core\App\Dispatcher;
use Mublo\Core\Rendering\AssetManager;
use Mublo\Core\Rendering\LayoutManager;
use Mublo\Core\Rendering\FrontViewRenderer;
use Mublo\Core\Rendering\AdminViewRenderer;
use Mublo\Core\Session\SessionInterface;
use Mublo\Infrastructure\Session\SessionManager;
use Mublo\Core\Cookie\CookieInterface;
use Mublo\Infrastructure\Cookie\CookieManager;

use Mublo\Infrastructure\Database\DatabaseManager;
use Mublo\Infrastructure\Database\Database;
use Mublo\Infrastructure\Log\Logger;
use Mublo\Infrastructure\Maintenance\DailyStorageCleanup;
use Mublo\Infrastructure\Cache\CacheInterface;
use Mublo\Infrastructure\Cache\CacheFactory;
use Mublo\Infrastructure\Cache\DomainCache;
use Mublo\Infrastructure\Security\RateLimiter;
use Mublo\Infrastructure\Storage\FileUploader;
use Mublo\Infrastructure\Storage\SecureFileService;
use Mublo\Contract\AI\AiGatewayInterface;
use Mublo\Contract\AI\AiAssetCatalogInterface;
use Mublo\Contract\Notification\MemberNotificationPublisherInterface;
use Mublo\Contract\Notification\NotificationTemplateContextInterface;
use Mublo\Service\AI\CoreAiGateway;
use Mublo\Service\AI\CoreAiAssetCatalog;
use Mublo\Service\Notification\MemberNotificationService;
use Mublo\Service\Notification\NotificationTemplateUiHelper;
use Mublo\Core\Env\Env;

use Mublo\Core\Registry\ContractRegistry;
use Mublo\Core\Registry\CategoryProviderRegistry;
use Mublo\Core\Event\EventDispatcher;
use Mublo\Core\Event\Subscriber\MemberQuerySubscriber;
use Mublo\Core\Event\Domain\DomainEventSubscriber;
use Mublo\Service\Search\SearchService;
use Mublo\Service\Admin\AdminMenuService;
use Mublo\Service\Admin\AdminPermissionService;
use Mublo\Service\Auth\AuthService;
use Mublo\Contract\Auth\AuthContextInterface;
use Mublo\Contract\Auth\MemberAuthenticatorInterface;
use Mublo\Contract\Member\MemberQueryInterface;
use Mublo\Contract\Member\MemberActionQueryInterface;
use Mublo\Contract\Member\PolicyQueryInterface;
use Mublo\Contract\Site\ManagedSiteGatewayInterface;
use Mublo\Service\Auth\LoginAttemptService;
use Mublo\Service\Menu\MenuService;
use Mublo\Service\Block\BlockKitApplier;
use Mublo\Service\Block\BlockKitExporter;
use Mublo\Service\Block\BlockContentSanitizer;
use Mublo\Service\Block\BlockColumnPayloadNormalizer;
use Mublo\Service\Block\BlockSkinService;
use Mublo\Service\Block\BlockKitScreenshot;
use Mublo\Service\Block\BlockRenderService;
use Mublo\Service\Block\BlockImageProcessor;
use Mublo\Service\Block\MainScreenComposition;
use Mublo\Service\System\InstallIdProvider;
use Mublo\Repository\Member\MemberRepository;
use Mublo\Service\Member\MemberQueryService;
use Mublo\Service\Member\MemberActionQueryService;
use Mublo\Service\Member\MemberActionRegistry;
use Mublo\Core\Middleware\AdminMiddleware;
use Mublo\Core\Middleware\AuthMiddleware;
use Mublo\Core\Middleware\CsrfMiddleware;
use Mublo\Core\Middleware\SecurityHeadersMiddleware;
use Mublo\Core\Middleware\SessionMiddleware;
use Mublo\Core\Context\ContextBuilder;
use Mublo\Infrastructure\Security\CsrfManager;
use Mublo\Repository\Balance\BalanceLogRepository;
use Mublo\Repository\Balance\BalanceRankingRepository;
use Mublo\Repository\Balance\BalanceRepairAuditRepository;
use Mublo\Repository\Domain\DomainAliasRepository;
use Mublo\Repository\Domain\DomainRepository;
use Mublo\Repository\Member\AdminPermissionRepository;
use Mublo\Repository\Member\MemberLevelRepository;
use Mublo\Repository\Notification\MemberNotificationRepository;
use Mublo\Service\Balance\BalanceManager;
use Mublo\Service\Balance\BalanceRankingQueryService;
use Mublo\Service\Balance\BalanceResetManager;
use Mublo\Service\Domain\DomainResolver;
use Mublo\Infrastructure\Code\CodeGenerator;
use Mublo\Core\Context\Context;
use Mublo\Core\Extension\ExtensionLoadDiagnostics;
use Mublo\Core\Extension\MigrationRunner;
use Mublo\Service\Migration\CoreMigrationService;
use Mublo\Core\Report\Audit\ReportAuditLogger;
use Mublo\Core\Report\Contract\ReportRendererInterface;
use Mublo\Core\Report\Engine\ReportDefinitionRegistry;
use Mublo\Core\Report\Engine\ReportManager;
use Mublo\Core\Report\Engine\ReportRendererResolver;
use Mublo\Core\Report\Renderer\CsvReportRenderer;
use Mublo\Core\Report\Renderer\PdfReportRenderer;
use Mublo\Core\Report\Renderer\XlsxReportRenderer;
use Mublo\Core\Report\Security\AdminPermissionGate;
use Mublo\Core\Report\Store\ReportFileStore;

use Mublo\Core\Dashboard\DashboardWidgetRegistry;
use Mublo\Core\Dashboard\DashboardLayoutManager;
use Mublo\Core\Dashboard\LayoutSanitizer;
use Mublo\Core\Dashboard\SlotGridArranger;
use Mublo\Core\Dashboard\Widget\SystemInfoWidget;
use Mublo\Core\Dashboard\Widget\MemberStatsWidget;
use Mublo\Repository\DashboardLayoutRepository;

use Mublo\Infrastructure\Mail\Mailer;

/**
 * CoreServiceProvider
 * Class ServiceProvider
 *
 * 프레임워크 코어 구성요소 등록
 *
 * 책임:
 * - Router / Dispatcher
 * - Rendering 관련 객체 조립
 * - Database 연결
 *
 * 금지:
 * - 로직
 * - 조건 분기
 * 애플리케이션의 주요 서비스와 의존성을 컨테이너에 등록(Binding)하는 역할
 */
class ServiceProvider
{
    /**
     * 컨테이너에 서비스 등록
     *
     * @param DependencyContainer $container
     */
    public function register(DependencyContainer $container): void
    {
        // ====================================
        // 1. Infrastructure (기반)
        // ====================================

        // ------------------------------------
        // Database
        // ------------------------------------
        $container->singleton(
            DatabaseManager::class,
            fn () => DatabaseManager::getInstance()->loadFromConfig()
        );

        $container->singleton(Database::class, function (DependencyContainer $c) {
            $db = $c->get(DatabaseManager::class)->connect();

            // Logger 연결 (슬로우 쿼리 로깅)
            if ($c->has(Logger::class)) {
                $db->setLogger($c->get(Logger::class));
            }

            // 슬로우 쿼리 임계값 설정 (.env에서 읽기, 기본 1.0초)
            $threshold = (float) Env::get('DB_SLOW_QUERY_THRESHOLD', '1.0');
            $db->setSlowQueryThreshold($threshold);

            // 쿼리 로깅 활성화 (개발 모드에서만)
            $debug = Env::get('APP_DEBUG', false) === true;
            if ($debug) {
                $db->enableQueryLog(true);
            }

            return $db;
        });

        // ------------------------------------
        // Session
        // ------------------------------------
        $container->singleton(DailyStorageCleanup::class, function () {
            return new DailyStorageCleanup(MUBLO_STORAGE_PATH);
        });

        $container->singleton(SessionManager::class, function (DependencyContainer $c) {
            return new SessionManager($c->get(DailyStorageCleanup::class));
        });

        $container->singleton(SessionInterface::class, function (DependencyContainer $c) {
            return $c->get(SessionManager::class);
        });

        // ------------------------------------
        // Cache
        // ------------------------------------
        $container->singleton(CacheInterface::class, function () {
            return CacheFactory::getInstance();
        });

        // 공개 엔드포인트 남용 방지용 레이트 리미터 (Cache 기반)
        $container->singleton(RateLimiter::class, function (DependencyContainer $c) {
            return new RateLimiter($c->get(CacheInterface::class));
        });

        // DomainCache는 공유 CacheInterface 싱글톤과 분리된 독립 인스턴스를 사용.
        // Application::run()의 setDomainId() 호출이 DomainCache 경로에 영향을 주지 않도록 한다.
        // storage/cache/data/domains/ 전용 경로 → global/ 과 격리.
        $container->singleton(DomainCache::class, function () {
            return new DomainCache();
        });

        $container->singleton(DomainResolver::class, function (DependencyContainer $c) {
            return new DomainResolver(
                $c->get(DomainCache::class),
                fn(): DomainRepository => $c->get(DomainRepository::class),
                fn(): DomainAliasRepository => $c->get(DomainAliasRepository::class)
            );
        });

        $container->factory(ContextBuilder::class, function (DependencyContainer $c) {
            return new ContextBuilder(
                $c->get(DomainResolver::class),
                themeReadOverlay: $c->get(\Mublo\Contract\Site\ThemeReadOverlayInterface::class)
            );
        });

        // ------------------------------------
        // Cookie
        // ------------------------------------
        $container->singleton(CookieInterface::class, function () {
            return new CookieManager();
        });

        // ------------------------------------
        // File Uploader
        // ------------------------------------
        $container->singleton(FileUploader::class, function () {
            return new FileUploader();
        });

        // ------------------------------------
        // Secure File Service (보안 파일)
        // ------------------------------------
        $container->singleton(SecureFileService::class, function () {
            return new SecureFileService();
        });

        // Package / Plugin 공개 AI 계약. API 키는 구현체 밖으로 노출하지 않는다.
        $container->singleton(AiGatewayInterface::class, function (DependencyContainer $c) {
            return $c->get(CoreAiGateway::class);
        });
        $container->singleton(AiAssetCatalogInterface::class, function (DependencyContainer $c) {
            return $c->get(CoreAiAssetCatalog::class);
        });

        // ------------------------------------
        // Mailer (이메일 발송)
        // ------------------------------------
        $container->singleton(Mailer::class, function (DependencyContainer $c) {
            $logger = $c->has(Logger::class) ? $c->get(Logger::class) : null;
            return new Mailer(null, $logger);
        });

        // ------------------------------------
        // Contract Registry (범용 계약 레지스트리)
        // ------------------------------------
        $container->singleton(ContractRegistry::class, function (DependencyContainer $c) {
            $registry = new ContractRegistry();

            $registry->register(
                ReportRendererInterface::class,
                'csv',
                fn() => new CsvReportRenderer(),
                [
                    'label' => 'CSV',
                    'description' => '기본 CSV 렌더러',
                ]
            );
            $registry->register(
                ReportRendererInterface::class,
                'xlsx',
                fn() => new XlsxReportRenderer(),
                [
                    'label' => 'XLSX',
                    'description' => '기본 Excel 렌더러',
                ]
            );
            $registry->register(
                ReportRendererInterface::class,
                'pdf',
                fn() => new PdfReportRenderer(),
                [
                    'label' => 'PDF',
                    'description' => '기본 PDF 렌더러',
                ]
            );

            // 사이트 편집 — 코어 블록 콘텐츠 타입의 규격. 공통부(스킨·제목·표시)는 엔진이 맡고
            // 여기서는 아이템만 정한다. 메뉴 블록은 1차 메뉴를 골라 거르고, 비우면 전체 메뉴다.
            $registry->register(
                \Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface::class,
                'core_menu',
                fn() => new \Mublo\Contract\SiteEditor\ListItemsContentSchema(
                    [\Mublo\Enum\Block\BlockContentType::MENU->value],
                    fn(int $domainId): array => array_map(
                        static fn(array $m): array => ['id' => (string) $m['menu_code'], 'label' => (string) $m['label']],
                        $c->get(\Mublo\Service\Menu\MenuService::class)->getItems($domainId, true)
                    ),
                    0,
                    'items 를 비우면 메뉴 전체를 보여 준다.'
                )
            );
            $registry->register(
                \Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface::class,
                'core_outlogin',
                fn() => new \Mublo\Contract\SiteEditor\ListItemsContentSchema(
                    [\Mublo\Enum\Block\BlockContentType::OUTLOGIN->value],
                    null
                )
            );

            // 사이트 편집 미리보기 — 바꾼 약관을 약관 화면·가입 동의 화면에 보인다(policy.update·policy.add).
            $registry->register(
                \Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface::class,
                'core_policy',
                fn() => new \Mublo\Service\SiteEditor\Policy\PolicyPreviewOverlay(
                    $c->get(\Mublo\Service\Member\PolicyReadOverlay::class)
                )
            );

            // 사이트 편집이 만든 공개 사본(/storage/D{n}/site/ai/)은 로고·블록·배너가 함께 쓸 수 있어
            // 블록 저장의 이미지 정리가 지우지 않는다(사본은 지우지 않는 정책).
            $registry->register(
                \Mublo\Contract\Block\BlockImageRetentionInterface::class,
                'site_editor_ai_images',
                fn() => new class implements \Mublo\Contract\Block\BlockImageRetentionInterface {
                    public function isRetained(string $imageUrl): bool
                    {
                        return preg_match(\Mublo\Contract\SiteEditor\SiteImagePublisherInterface::PUBLIC_PATH_PATTERN, $imageUrl) === 1;
                    }
                }
            );

            // 이메일 채널 역할 분담: 발송(전송로)은 코어 게이트웨이가 항상 담당하고,
            // 템플릿(내용물)은 EmailTemplateProviderInterface 공급자(예: EmailNotify)가 공급한다.
            // 과거에는 전용 플러그인이 게이트웨이까지 등록했으나, UI(채널 트리의 이메일
            // 기본 노출)와 실행(게이트웨이 부재 시 발송 실패)이 어긋나 전송로를 코어로 승격.
            $registry->register(
                \Mublo\Contract\Notification\NotificationGatewayInterface::class,
                'core_email',
                fn() => new \Mublo\Core\Notification\EmailNotificationGateway(
                    $c->get(\Mublo\Infrastructure\Mail\Mailer::class),
                    $c->get(ContractRegistry::class),
                    fn() => $c->has(\Mublo\Core\Context\Context::class)
                        ? $c->get(\Mublo\Core\Context\Context::class)->getDomainId()
                        : null,
                    // 도메인 이메일 전송 정책 — 기본설정 > 이메일 발송 활성화
                    fn(int $domainId) => (bool) ($c->get(\Mublo\Service\Domain\DomainSettingsService::class)
                        ->getSiteConfig($domainId)['email_channel_enabled'] ?? true)
                ),
                [
                    'label' => '이메일',
                    'icon' => 'bi-envelope',
                    'description' => '코어 Mailer(서버 메일/SMTP) 기반 이메일 발송 — 템플릿은 EmailTemplateProvider 계약으로 공급',
                    'channels' => ['email'],
                ]
            );

            return $registry;
        });

        // 항상 하나의 코어 구현이 존재하는 안정 계약은 생성자 주입으로 소비한다.
        $container->singleton(
            \Mublo\Contract\Block\BlockKitGatewayInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockKitGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Block\BlockPageQueryInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockPageService::class)
        );
        $container->singleton(
            \Mublo\Contract\Block\BlockPageMutationInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockPageMutationGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Block\BlockContentCacheInvalidatorInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockContentCacheInvalidator::class)
        );
        $container->singleton(
            \Mublo\Contract\Block\BlockPreviewRendererInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockPreviewRenderer::class)
        );
        $container->singleton(
            \Mublo\Contract\Block\BlockMutationInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockMutationGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Block\BlockRestoreInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockMutationGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Block\HtmlBlockDraftInterface::class,
            fn (DependencyContainer $c) => new \Mublo\Service\AI\HtmlBlockDraftGateway(
                $c->get(\Mublo\Service\AI\HtmlBlockAiService::class),
                $c->get(\Mublo\Service\Domain\DomainSettingsService::class)
            )
        );
        // 프레임 AI 는 프레임 정책 정화기(템플릿 토큰·#mubloPanelToggle 보존)를 써야 한다.
        // 자동 주입에 맡기면 블록용 기본 정화기가 들어가 헤더 토글이 지워지고 계약 검증에서 항상 거절된다.
        $container->singleton(
            \Mublo\Service\AI\FrameAiService::class,
            fn (DependencyContainer $c) => new \Mublo\Service\AI\FrameAiService(
                $c->get(\Mublo\Service\AI\DomainAiConfigService::class),
                $c->get(\Mublo\Repository\AI\AiUsageRepository::class),
                $c->get(\Mublo\Service\AI\Provider\AiProviderFactory::class),
                $c->get(\Mublo\Service\AI\ScopedCssSanitizer::class),
                $c->get(\Mublo\Service\AI\FrameAiPromptBuilder::class),
                $c->get(\Mublo\Service\AI\FrameTemplateContractValidator::class),
                $c->get(\Mublo\Service\AI\ResponsiveCssAuditor::class),
                $c->get(\Mublo\Repository\AI\AiGenerationRecordRepository::class),
                \Mublo\Service\AI\FrameAiPolicy::sanitizer()
            )
        );
        $container->singleton(
            \Mublo\Contract\Frame\FrameDraftInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\AI\FrameDraftGateway::class)
        );
        // 사이트 편집 미리보기 동안 약관을 변경안 값으로 읽는다(요청 메모리 안에서만, 화면용 읽기만).
        $container->singleton(
            \Mublo\Service\Member\PolicyReadOverlay::class,
            fn () => new \Mublo\Service\Member\PolicyReadOverlay()
        );
        // 사이트 편집 미리보기 동안 헤더·푸터 게시본을 변경안 값으로 읽는다(요청 메모리 안에서만).
        $container->singleton(
            \Mublo\Service\Frame\FrameReadOverlay::class,
            fn () => new \Mublo\Service\Frame\FrameReadOverlay()
        );
        $container->singleton(
            \Mublo\Contract\Block\BlockMutationPreviewInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockMutationPreviewGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Block\BlockReadOverlayInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockReadOverlay::class)
        );
        $container->singleton(
            \Mublo\Contract\Block\BlockImageCleanupInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockImageCleanupGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Block\BlockRenderContextInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Block\BlockRenderContext::class)
        );
        $container->singleton(
            \Mublo\Contract\Board\BoardReadOverlayInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Board\BoardReadOverlay::class)
        );
        $container->singleton(
            \Mublo\Contract\Board\BoardGroupReadOverlayInterface::class,
            fn () => new \Mublo\Service\Board\BoardGroupReadOverlay()
        );
        $container->singleton(
            \Mublo\Contract\Site\CompanyInfoInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Domain\DomainSettingsService::class)
        );
        $container->singleton(
            \Mublo\Contract\Site\SiteProvisioningInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Site\SiteProvisioningGateway::class)
        );
        // 사이트 편집 — AI 자산 이미지를 로고·파비콘·공유 이미지용 공개 사본으로 내보낸다.
        $container->singleton(
            \Mublo\Contract\SiteEditor\SiteImagePublisherInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\SiteEditor\Image\SiteImagePublisher::class)
        );
        $container->singleton(
            \Mublo\Contract\Site\SiteMutationRecorderInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Site\SiteMutationRecorder::class)
        );
        $container->singleton(
            \Mublo\Contract\Site\ThemeReadOverlayInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Site\ThemeReadOverlay::class)
        );
        $container->singleton(
            \Mublo\Contract\Menu\MenuManagementInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Menu\MenuManagementGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Menu\MenuItemQueryInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Menu\MenuManagementGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Menu\MenuRevisionCollectorInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Contract\Menu\MenuManagementInterface::class)
        );
        $container->singleton(
            \Mublo\Contract\Menu\MenuTreeManagementInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Menu\MenuTreeManagementGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Menu\MenuReadOverlayInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Menu\MenuReadOverlay::class)
        );
        // 사이트 편집 미리보기 — 저장된 최종 상태를 이번 요청의 read overlay 로 등록한다.
        $container->singleton(
            \Mublo\Service\SiteEditor\Preview\SitePreviewOverlayLoader::class,
            fn (DependencyContainer $c) => new \Mublo\Service\SiteEditor\Preview\SitePreviewOverlayLoader(
                $c->get(\Mublo\Contract\Block\BlockReadOverlayInterface::class),
                $c->get(\Mublo\Contract\Menu\MenuReadOverlayInterface::class),
                $c->get(\Mublo\Contract\Site\ThemeReadOverlayInterface::class),
                $c->get(\Mublo\Contract\Board\BoardReadOverlayInterface::class),
                $c->get(\Mublo\Contract\Board\BoardGroupReadOverlayInterface::class),
                $c->get(\Mublo\Contract\Block\BlockMutationInterface::class),
                $c->get(\Mublo\Contract\Menu\MenuTreeManagementInterface::class),
                $c->get(ContractRegistry::class),
                static fn (Context $context) => $c->get(ContextBuilder::class)->reapplyThemeOverlay($context),
                $c->get(\Mublo\Service\Block\BlockPageReadOverlay::class),
                $c->get(\Mublo\Contract\Block\BlockPageMutationInterface::class),
                $c->get(BlockRenderService::class),
                $c->get(\Mublo\Service\Frame\FrameReadOverlay::class)
            )
        );
        $container->singleton(
            \Mublo\Contract\Site\DomainQueryInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Domain\DomainQueryGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Member\MemberAccountGatewayInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Member\MemberAccountGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Auth\ReauthenticationInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Auth\ReauthenticationService::class)
        );
        $container->singleton(
            \Mublo\Contract\Member\MemberLevelCatalogInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Member\MemberLevelCatalog::class)
        );
        $container->singleton(
            \Mublo\Contract\Security\SensitiveValueCodecInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Member\SensitiveValueCodec::class)
        );
        $container->singleton(
            \Mublo\Contract\Extension\ExtensionCatalogInterface::class,
            fn (DependencyContainer $c) => new \Mublo\Service\Extension\ExtensionCatalog(
                $c->get(\Mublo\Service\Extension\ExtensionService::class)
            )
        );
        $container->singleton(
            \Mublo\Contract\CustomField\CustomFieldValueValidatorInterface::class,
            fn () => new \Mublo\Service\CustomField\CustomFieldValueValidator()
        );
        $container->singleton(
            \Mublo\Contract\CustomField\CustomFieldFileManagerInterface::class,
            fn (DependencyContainer $c) => new \Mublo\Service\CustomField\CustomFieldFileManager(
                new \Mublo\Service\CustomField\CustomFieldFileHandler(
                    $c->get(SecureFileService::class),
                    $c->get(FileUploader::class)
                )
            )
        );

        // ------------------------------------
        // Event System
        // ------------------------------------
        $container->singleton(EventDispatcher::class, function (DependencyContainer $c) {
            return new EventDispatcher(function (
                string $message,
                ?\Throwable $e = null,
                ?\Mublo\Core\Event\EventInterface $event = null,
                array $diagnostic = []
            ) use ($c): void {
                if ($c->has(Logger::class)) {
                    $c->get(Logger::class)->channel('error')->warning($message, $diagnostic);
                    return;
                }

                error_log($message);
            },
            // 개발 환경에서는 구독자 예외를 삼키지 않는다 — 조용히 사라진 기능을
            // 로그를 뒤지기 전에 알아채기 위해서다. 운영에서는 그대로 삼킨다.
            rethrowListenerFailures: env('APP_ENV', 'production') !== 'production');
        });

        $container->singleton(NotificationTemplateUiHelper::class, function (DependencyContainer $c) {
            return new NotificationTemplateUiHelper(
                $c->get(Database::class),
                $c->get(EventDispatcher::class)
            );
        });
        $container->singleton(NotificationTemplateContextInterface::class, function (DependencyContainer $c) {
            return $c->get(NotificationTemplateUiHelper::class);
        });

        // 채널 트리 조립기 (조립 계층 단일 구현) — AutoForm 액션 UI·Mshop FSM 드롭다운 등 공용
        $container->singleton(\Mublo\Service\Notification\NotificationChannelTreeBuilder::class, function (DependencyContainer $c) {
            return new \Mublo\Service\Notification\NotificationChannelTreeBuilder(
                $c->get(\Mublo\Core\Registry\ContractRegistry::class),
                $c->get(EventDispatcher::class)
            );
        });
        // 확장은 구현체가 아니라 이 계약으로 소비한다
        $container->singleton(\Mublo\Contract\Notification\NotificationChannelTreeBuilderInterface::class, function (DependencyContainer $c) {
            return $c->get(\Mublo\Service\Notification\NotificationChannelTreeBuilder::class);
        });

        // ====================================
        // 2. Repository (데이터 접근)
        // ====================================

        $container->singleton(MemberRepository::class, function (DependencyContainer $c) {
            return new MemberRepository($c->get(Database::class));
        });

        $container->singleton(MemberQueryInterface::class, function (DependencyContainer $c) {
            return new MemberQueryService($c->get(MemberRepository::class));
        });

        $container->singleton(
            \Mublo\Contract\Member\MemberPublicAppearanceQueryInterface::class,
            fn (DependencyContainer $c) => new \Mublo\Service\Member\MemberPublicAppearanceQueryService(
                $c->get(Database::class)
            )
        );

        // 조건으로 회원 고르기 (쿠폰 일괄 지급 등 대상 선정)
        $container->singleton(\Mublo\Contract\Member\MemberSegmentQueryInterface::class, fn(DependencyContainer $c) =>
            new \Mublo\Service\Member\MemberSegmentQueryService($c->get(Database::class))
        );

        $container->singleton(MemberActionRegistry::class, function (DependencyContainer $c) {
            return new MemberActionRegistry(
                $c->get(EventDispatcher::class),
                static function (string $message, array $context) use ($c): void {
                    if ($c->has(Logger::class)) {
                        $c->get(Logger::class)->channel('error')->warning($message, $context);
                    }
                }
            );
        });

        $container->singleton(MemberActionQueryInterface::class, function (DependencyContainer $c) {
            return new MemberActionQueryService(
                $c->get(MemberActionRegistry::class),
                static fn (): ?int => $c->has(Context::class)
                    ? $c->get(Context::class)->getDomainId()
                    : null
            );
        });

        $container->singleton(
            \Mublo\Contract\Member\MemberCustomFieldQueryInterface::class,
            function (DependencyContainer $c) {
                return new \Mublo\Service\Member\MemberCustomFieldQueryService(
                    $c->get(\Mublo\Repository\Member\MemberFieldRepository::class),
                    $c->get(\Mublo\Service\Member\MemberService::class)
                );
            }
        );

        $container->singleton(PolicyQueryInterface::class, function (DependencyContainer $c) {
            return $c->get(\Mublo\Service\Member\PolicyService::class);
        });

        $container->singleton(MemberNotificationRepository::class, function (DependencyContainer $c) {
            return new MemberNotificationRepository($c->get(Database::class));
        });

        $container->singleton(BalanceLogRepository::class, function (DependencyContainer $c) {
            return new BalanceLogRepository($c->get(Database::class));
        });

        $container->singleton(BalanceRankingRepository::class, function (DependencyContainer $c) {
            return new BalanceRankingRepository($c->get(Database::class));
        });

        $container->singleton(BalanceRepairAuditRepository::class, function (DependencyContainer $c) {
            return new BalanceRepairAuditRepository($c->get(Database::class));
        });

        $container->singleton(DashboardLayoutRepository::class, function (DependencyContainer $c) {
            return new DashboardLayoutRepository($c->get(Database::class));
        });

        // ====================================
        // 3. Service (비즈니스 로직)
        // ====================================

        $container->singleton(MemberNotificationService::class, function (DependencyContainer $c) {
            return new MemberNotificationService(
                $c->get(MemberNotificationRepository::class),
                $c->get(MemberRepository::class),
                $c->get(EventDispatcher::class)
            );
        });

        $container->singleton(MemberNotificationPublisherInterface::class, function (DependencyContainer $c) {
            return $c->get(MemberNotificationService::class);
        });

        // ------------------------------------
        // Auth
        // ------------------------------------
        $container->singleton(LoginAttemptService::class, function (DependencyContainer $c) {
            // 로그인 제한은 설정이 없으면 성립하지 않는다 — 부재를 기본값으로 덮지 않는다.
            // (배열이 아닌 경우는 ConfigFile 이 예외로 잡는다)
            if (!ConfigFile::exists('security')) {
                throw new \RuntimeException(
                    'Missing security configuration. Run the installer or create config/security.php.'
                );
            }

            $securityConfig = ConfigFile::load('security');

            return new LoginAttemptService(
                $c->get(Database::class),
                $securityConfig['login_rate_limiting'] ?? []
            );
        });

        $container->singleton(AuthService::class, function (DependencyContainer $c) {
            return new AuthService(
                $c->get(SessionInterface::class),
                $c->get(MemberRepository::class),
                $c->get(\Mublo\Core\Crypto\PasswordHasher::class),
                $c->get(CsrfManager::class),
                $c->get(\Mublo\Core\Event\EventDispatcher::class),
                $c->get(LoginAttemptService::class)
            );
        });

        $container->singleton(
            AuthContextInterface::class,
            fn (DependencyContainer $c) => $c->get(AuthService::class)
        );
        $container->singleton(
            MemberAuthenticatorInterface::class,
            fn (DependencyContainer $c) => $c->get(AuthService::class)
        );
        $container->singleton(
            ManagedSiteGatewayInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Domain\ManagedSiteGateway::class)
        );
        $container->singleton(
            \Mublo\Contract\Frame\DomainFrameEditorInterface::class,
            fn (DependencyContainer $c) => $c->get(\Mublo\Service\Frame\DomainFrameService::class)
        );

        // ------------------------------------
        // Admin Menu
        // ------------------------------------
        $container->singleton(AdminMenuService::class, function (DependencyContainer $c) {
            return new AdminMenuService(
                $c->get(EventDispatcher::class),
                $c->get(AdminPermissionService::class)
            );
        });

        // ------------------------------------
        // Admin Permission
        // ------------------------------------
        $container->singleton(AdminPermissionService::class, function (DependencyContainer $c) {
            return new AdminPermissionService(
                $c->get(Database::class),
                $c->get(AdminPermissionRepository::class),
                $c->get(MemberLevelRepository::class)
            );
        });

        // ------------------------------------
        // Block Render
        // ------------------------------------
        $container->singleton(BlockContentSanitizer::class, fn () => new BlockContentSanitizer());
        $container->singleton(BlockColumnPayloadNormalizer::class, function (DependencyContainer $c) {
            return new BlockColumnPayloadNormalizer(
                $c->get(BlockContentSanitizer::class),
                $c->get(BlockSkinService::class)
            );
        });
        $container->singleton(InstallIdProvider::class, fn () => new InstallIdProvider());
        $container->singleton(BlockKitScreenshot::class, function (DependencyContainer $c) {
            return new BlockKitScreenshot($c->get(\Mublo\Infrastructure\Image\ImageProcessor::class));
        });
        $container->singleton(BlockKitExporter::class, function (DependencyContainer $c) {
            return new BlockKitExporter(
                $c->get(\Mublo\Repository\Block\BlockRowRepository::class),
                $c->get(\Mublo\Repository\Block\BlockColumnRepository::class),
                $c->get(BlockContentSanitizer::class),
                $c->get(MainScreenComposition::class),
                $c->get(\Mublo\Repository\Block\BlockColumnContentRepository::class)
            );
        });
        $container->singleton(BlockKitApplier::class, function (DependencyContainer $c) {
            return new BlockKitApplier(
                $c->get(BlockContentSanitizer::class),
                $c->get(\Mublo\Repository\Block\BlockRowRepository::class),
                $c->get(\Mublo\Repository\Block\BlockColumnRepository::class),
                $c->get(\Mublo\Repository\Block\BlockPageRepository::class),
                $c->get(BlockRenderService::class),
                $c->get(\Mublo\Service\Domain\DomainSettingsService::class),
                $c->get(InstallIdProvider::class),
                $c->get(\Mublo\Service\Extension\ExtensionCompatibility::class),
                $c->get(BlockColumnPayloadNormalizer::class),
                $c->get(MainScreenComposition::class),
                $c->get(EventDispatcher::class),
                $c->get(\Mublo\Repository\Block\BlockRowRevisionRepository::class),
                $c->get(BlockImageProcessor::class),
                $c->get(\Mublo\Service\Block\BlockColumnContentService::class),
                // 킷이 바꾼 행을 블록 편집과 같은 규칙으로 사이트 변경 revision에 남긴다
                $c->get(\Mublo\Service\Block\BlockRowService::class),
                $c->get(\Mublo\Contract\Site\SiteMutationRecorderInterface::class)
            );
        });
        $container->singleton(\Mublo\Service\Block\BlockKitLibrary::class, function (DependencyContainer $c) {
            return new \Mublo\Service\Block\BlockKitLibrary(
                $c->get(\Mublo\Repository\Block\BlockKitRepository::class),
                $c->get(BlockKitApplier::class),
                $c->get(\Mublo\Service\Block\BlockKitScreenshot::class),
                $c->get(\Mublo\Repository\Block\BlockKitApplicationRepository::class),
                $c->get(\Mublo\Service\Domain\DomainSettingsService::class)
            );
        });
        $container->singleton(\Mublo\Service\Block\BlockKitGateway::class, function (DependencyContainer $c) {
            return new \Mublo\Service\Block\BlockKitGateway(
                $c->get(BlockKitApplier::class),
                $c->get(\Mublo\Service\Block\BlockKitScreenshot::class),
                $c->get(\Mublo\Infrastructure\Database\Database::class)
            );
        });

        $container->singleton(BlockRenderService::class, function (DependencyContainer $c) {
            return new BlockRenderService(
                $c->get(\Mublo\Repository\Block\BlockRowRepository::class),
                $c->get(\Mublo\Repository\Block\BlockColumnRepository::class),
                $c->get(CacheInterface::class),
                $c,
                $c->get(\Mublo\Repository\Block\BlockColumnContentRepository::class),
                $c->get(\Mublo\Contract\Block\BlockReadOverlayInterface::class),
                $c->get(EventDispatcher::class)
            );
        });

        // ------------------------------------
        // Balance Manager (포인트/잔액 관리)
        // ------------------------------------
        $container->singleton(BalanceManager::class, function (DependencyContainer $c) {
            return new BalanceManager(
                $c->get(BalanceLogRepository::class),
                $c->get(BalanceRepairAuditRepository::class),
                $c->get(MemberRepository::class),
                $c->get(Database::class),
                $c->get(EventDispatcher::class)
            );
        });

        // 공개 확장 계약 — 확장은 구현체가 아니라 이 인터페이스로 소비한다
        $container->singleton(
            \Mublo\Contract\Balance\BalanceGatewayInterface::class,
            fn(DependencyContainer $c) => $c->get(BalanceManager::class)
        );

        $container->singleton(BalanceRankingQueryService::class, function (DependencyContainer $c) {
            return new BalanceRankingQueryService($c->get(BalanceRankingRepository::class));
        });

        $container->singleton(
            \Mublo\Contract\Balance\BalanceRankingQueryInterface::class,
            fn(DependencyContainer $c) => $c->get(BalanceRankingQueryService::class)
        );

        $container->singleton(BalanceResetManager::class, function (DependencyContainer $c) {
            return new BalanceResetManager($c->get(Database::class));
        });

        $container->singleton(
            \Mublo\Contract\Balance\BalanceResetGatewayInterface::class,
            fn(DependencyContainer $c) => $c->get(BalanceResetManager::class)
        );

        // ------------------------------------
        // Migration (Core 마이그레이션 추적)
        // ------------------------------------
        $container->singleton(ExtensionLoadDiagnostics::class, function () {
            return new ExtensionLoadDiagnostics();
        });

        $container->singleton(CoreMigrationService::class, function (DependencyContainer $c) {
            return new CoreMigrationService($c->get(Database::class));
        });

        $container->singleton(\Mublo\Service\System\SystemService::class, function (DependencyContainer $c) {
            return new \Mublo\Service\System\SystemService(
                $c->get(Database::class),
                $c->get(\Mublo\Infrastructure\Cache\DomainCache::class),
                $c->get(SecureFileService::class)
            );
        });

        // ------------------------------------
        // Dashboard
        // ------------------------------------
        $container->singleton(DashboardWidgetRegistry::class, function () {
            return new DashboardWidgetRegistry();
        });

        $container->singleton(LayoutSanitizer::class, function () {
            return new LayoutSanitizer();
        });

        $container->singleton(SlotGridArranger::class, function () {
            return new SlotGridArranger();
        });

        $container->singleton(DashboardLayoutManager::class, function (DependencyContainer $c) {
            return new DashboardLayoutManager(
                $c->get(DashboardLayoutRepository::class),
                $c->get(DashboardWidgetRegistry::class),
                $c->get(LayoutSanitizer::class)
            );
        });

        // ------------------------------------
        // Report
        // ------------------------------------
        $container->singleton(ReportDefinitionRegistry::class, function (DependencyContainer $c) {
            $registry = new ReportDefinitionRegistry();

            // 코어 리포트: 관리자 회원 목록 (회원 서비스는 내보낼 때 꺼낸다)
            $registry->register(new \Mublo\Service\Member\Report\MemberListReportDefinition($c));

            return $registry;
        });

        $container->singleton(AdminPermissionGate::class, function (DependencyContainer $c) {
            return new AdminPermissionGate(
                $c->get(AuthService::class),
                $c->get(AdminPermissionService::class)
            );
        });

        $container->singleton(ReportRendererResolver::class, function (DependencyContainer $c) {
            return new ReportRendererResolver(
                $c->get(ContractRegistry::class)
            );
        });

        $container->singleton(ReportFileStore::class, function () {
            return new ReportFileStore();
        });

        $container->singleton(ReportAuditLogger::class, function (DependencyContainer $c) {
            return new ReportAuditLogger(
                $c->has(Logger::class) ? $c->get(Logger::class) : null
            );
        });

        $container->singleton(ReportManager::class, function (DependencyContainer $c) {
            return new ReportManager(
                $c->get(ReportDefinitionRegistry::class),
                $c->get(ReportRendererResolver::class),
                $c->get(AdminPermissionGate::class),
                $c->get(ReportFileStore::class),
                $c->get(ReportAuditLogger::class)
            );
        });

        // ====================================
        // 4. Middleware
        // ====================================

        $container->singleton(AdminMiddleware::class, function (DependencyContainer $c) {
            return new AdminMiddleware(
                $c->get(AuthService::class),
                $c->get(AdminMenuService::class),
                $c->get(AdminPermissionService::class),
                $c->has(Logger::class) ? $c->get(Logger::class) : null
            );
        });

        $container->singleton(AuthMiddleware::class, function (DependencyContainer $c) {
            return new AuthMiddleware(
                $c->get(AuthService::class)
            );
        });

        $container->singleton(CsrfManager::class, function (DependencyContainer $c) {
            return new CsrfManager($c->get(SessionInterface::class));
        });
        $container->singleton(
            \Mublo\Contract\Security\CsrfTokenProviderInterface::class,
            fn (DependencyContainer $c) => $c->get(CsrfManager::class)
        );

        $container->singleton(CsrfMiddleware::class, function (DependencyContainer $c) {
            $csrf = new CsrfMiddleware($c->get(CsrfManager::class));
            // Core CSRF 예외 경로
            $csrf->addExcludePath('/api/track/');
            // 정적 파일 — 아래 세션 예외와 짝이다(CSRF 토큰 준비가 세션을 되살리지 않게)
            $csrf->addExcludePath('/serve/');
            // 사이트 편집 API — 쿠키가 아닌 요청 서명·토큰으로 인증한다(SiteEditorController)
            $csrf->addExcludePath('/api/v1/site-editor/');
            return $csrf;
        });

        $container->singleton(SecurityHeadersMiddleware::class, fn () => new SecurityHeadersMiddleware());

        // 전역 파이프라인이 쓰는 미들웨어는 셋 다 여기서 등록한다.
        // SessionMiddleware 만 빠져 있으면 확장이 has() 로 물었을 때 CsrfMiddleware 와
        // 결과가 갈린다(PSR-11 has 는 명시 등록만 true). 실제로 PG 플러그인들이
        // has() 가드 안에서 addExcludePath 를 호출하다 통째로 무시된 적이 있다.
        $container->singleton(SessionMiddleware::class, function (DependencyContainer $c) {
            $session = new SessionMiddleware($c->get(SessionManager::class));
            // 정적 파일(/serve/…)은 세션을 열지 않는다. 세션을 열면 새 방문자에게 Set-Cookie 가 붙어
            // CDN 이 CSS·JS 를 저장하지 못한다. /serve/ 는 확장을 부팅하지 않는 경로라
            // (Application::isPublicApiRequest) 확장의 boot() 에서는 뺄 수 없어 코어 기본값으로 둔다.
            $session->addExcludePath('/serve/');
            // 사이트 편집 API 는 세션을 쓰지 않는다 — 외부 앱 요청마다 세션을 만들지 않는다
            $session->addExcludePath('/api/v1/site-editor/');
            return $session;
        });

        // ====================================
        // 5. Rendering
        // ====================================

        $container->factory(
            LayoutManager::class,
            fn () => new LayoutManager()
        );

        $container->singleton(AssetManager::class, fn () => new AssetManager());
        $container->singleton(CategoryProviderRegistry::class, fn () => new CategoryProviderRegistry());
        $container->singleton(\Mublo\Core\Rendering\FrontViewRuntime::class, fn () => new \Mublo\Core\Rendering\FrontViewRuntime());

        $container->factory(
            FrontViewRenderer::class,
            fn (DependencyContainer $c) => new FrontViewRenderer(
                $c->get(LayoutManager::class),
                $c->get(AuthService::class),
                $c->get(MenuService::class),
                $c->get(BlockRenderService::class),
                $c->get(CsrfManager::class),
                $c->get(EventDispatcher::class),
                $c->get(AssetManager::class),
                $c->get(CategoryProviderRegistry::class),
                $c->get(MemberNotificationService::class),
                $c->get(\Mublo\Repository\Frame\DomainFrameOverrideRepository::class),
                $c->get(\Mublo\Core\Rendering\FrontViewRuntime::class),
                $c->get(\Mublo\Service\Frame\FrameReadOverlay::class)
            )
        );

        $container->factory(
            AdminViewRenderer::class,
            fn (DependencyContainer $c) => new AdminViewRenderer(
                $c->get(AdminMenuService::class),
                $c->get(\Mublo\Service\Auth\AuthService::class),
                $c->get(CsrfManager::class),
                $c->get(AssetManager::class)
            )
        );

        // ====================================
        // 6. Router / Dispatcher
        // ====================================

        $container->factory(
            Router::class,
            fn (DependencyContainer $c) => new Router($c)
        );

        $container->factory(
            Dispatcher::class,
            fn (DependencyContainer $c) => new Dispatcher($c)
        );

        // ====================================
        // 7. Utility
        // ====================================

        // Code Generator (Context 의존)
        $container->factory(CodeGenerator::class, function (DependencyContainer $c) {
            return new CodeGenerator(
                $c->get(Database::class),
                $c->get(Context::class)
            );
        });

        // Migration Runner (Core / Plugin / Package DB 마이그레이션 통합)
        $container->singleton(MigrationRunner::class, function (DependencyContainer $c) {
            return new MigrationRunner($c->get(Database::class));
        });

        // ------------------------------------
        // Search (전체 검색)
        // ------------------------------------
        $container->singleton(SearchService::class, function (DependencyContainer $c) {
            return new SearchService($c->get(EventDispatcher::class));
        });

    }

    /**
     * Core 이벤트 구독자 등록
     *
     * Application.boot()에서 ServiceProvider.register() 이후 호출.
     * EventDispatcher가 준비된 후에 Core 구독자를 등록한다.
     */
    public function bootSubscribers(DependencyContainer $container): void
    {
        $eventDispatcher = $container->get(EventDispatcher::class);

        // 회원 조회 이벤트 구독자 (Package/Plugin → Core 회원 데이터 조회)
        $eventDispatcher->addSubscriber(
            new MemberQuerySubscriber(
                fn(): MemberRepository => $container->get(MemberRepository::class),
                fn(): MemberLevelRepository => $container->get(MemberLevelRepository::class),
            )
        );

        // Core 대시보드 위젯 등록
        // Note: boot 시점에는 Context 미존재 → Closure로 지연 해석
        $domainIdResolver = fn() => $container->has(Context::class)
            ? $container->get(Context::class)->getDomainId()
            : null;
        $registry = $container->get(DashboardWidgetRegistry::class);

        $registry->register('core.system_info', new SystemInfoWidget(), 0);
        $registry->register(
            'core.member_stats',
            new MemberStatsWidget(fn(): MemberRepository => $container->get(MemberRepository::class), $domainIdResolver),
            1
        );
        // 번들 시작 킷 안내 — 설치 직후 "메인을 어떻게 채우지?"의 답
        $registry->register(
            'core.starter_kits',
            new \Mublo\Core\Dashboard\Widget\StarterKitWidget(
                fn(): \Mublo\Infrastructure\Database\Database => $container->get(\Mublo\Infrastructure\Database\Database::class),
                $domainIdResolver
            ),
            2
        );

        // 블록 페이지 → 메뉴 아이템 자동 등록/삭제
        $eventDispatcher->addSubscriber(
            new \Mublo\Subscriber\BlockPageMenuSubscriber($container)
        );

        // 사이트 편집 미리보기(?_mublo_site_preview=토큰) — 토큰이 있는 요청에서만 엔진·overlay 를 만든다
        $eventDispatcher->addSubscriber(new \Mublo\Service\SiteEditor\Preview\SitePreviewSubscriber(
            static fn (): \Mublo\Service\SiteEditor\SiteEditEngine => $container->get(\Mublo\Service\SiteEditor\SiteEditEngine::class),
            static fn (): \Mublo\Service\SiteEditor\Preview\SitePreviewOverlayLoader => $container->get(\Mublo\Service\SiteEditor\Preview\SitePreviewOverlayLoader::class),
        ));

        // 회원 활동 기록 (사이트 설정에서 켠 경우만 쌓음) + 관리자 회원 화면 "최근 활동"
        $eventDispatcher->addSubscriber(new \Mublo\Subscriber\MemberActivitySubscriber(
            fn(): \Mublo\Repository\Member\MemberActivityRepository => new \Mublo\Repository\Member\MemberActivityRepository(
                $container->get(Database::class)
            ),
            fn() => $container->has(Context::class) ? $container->get(Context::class)->getDomainInfo() : null,
            $container->has(Logger::class) ? $container->get(Logger::class) : null
        ));

    }

    /**
     * 확장(Plugin/Package) 로드 후 Core 이벤트 구독자 등록
     *
     * Application.loadEnabledExtensions() 이후 호출.
     * PolicyService, ExtensionService 등 Package 의존 서비스 사용.
     */
    public static function bootPostExtensionSubscribers(DependencyContainer $container): void
    {
        $eventDispatcher = $container->get(EventDispatcher::class);

        // 도메인 생성/수정/삭제 이벤트 구독자 (기본 데이터 시딩)
        $eventDispatcher->addSubscriber(new DomainEventSubscriber(
            $container->get(MenuService::class),
            $container->get(\Mublo\Service\Member\PolicyService::class),
            $container->has(\Mublo\Service\Extension\ExtensionService::class)
                ? $container->get(\Mublo\Service\Extension\ExtensionService::class)
                : null,
            $container->get(Database::class),
            $container->has(\Mublo\Service\Block\BlockKitGateway::class)
                ? $container->get(\Mublo\Service\Block\BlockKitGateway::class)
                : null
        ));
    }
}
