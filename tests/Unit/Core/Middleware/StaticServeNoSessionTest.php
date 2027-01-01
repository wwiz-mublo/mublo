<?php
declare(strict_types=1);

namespace Tests\Unit\Core\Middleware;

use Mublo\Core\Container\DependencyContainer;
use Mublo\Core\Middleware\CsrfMiddleware;
use Mublo\Core\Middleware\SessionMiddleware;
use Mublo\Core\Provider\ServiceProvider;
use PHPUnit\Framework\TestCase;

/**
 * 코어가 등록하는 세션·CSRF 미들웨어는 정적 파일(/serve/…)을 건너뛴다.
 *
 * 세션을 열면 새 방문자에게 Set-Cookie 가 붙어 CDN 이 CSS·JS 를 저장하지 못한다.
 */
final class StaticServeNoSessionTest extends TestCase
{
    protected function setUp(): void
    {
        DependencyContainer::resetInstance();
    }

    protected function tearDown(): void
    {
        DependencyContainer::resetInstance();
    }

    public function testCoreRegisteredMiddlewaresSkipServePaths(): void
    {
        $container = DependencyContainer::getInstance();
        (new ServiceProvider())->register($container);

        $session = $container->get(SessionMiddleware::class);
        $csrf = $container->get(CsrfMiddleware::class);
        $sessionExcludes = (new \ReflectionProperty($session, 'excludePaths'))->getValue($session);
        $csrfExcludes = (new \ReflectionProperty($csrf, 'excludePaths'))->getValue($csrf);

        self::assertContains('/serve', $sessionExcludes, '정적 파일은 세션을 열지 않는다');
        self::assertContains('/serve', $csrfExcludes, 'CSRF 토큰 준비가 세션을 되살리지 않는다');
        self::assertNotContains('/', $sessionExcludes, '일반 화면은 세션을 그대로 연다');
    }
}
