<?php
declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Session;

use Mublo\Infrastructure\Session\SessionManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 세션 쿠키 이름 설정 — 없거나 틀린 값은 기본 이름, __Host- 접두사는 HTTPS 에서만
 */
final class SessionCookieNameTest extends TestCase
{
    #[DataProvider('names')]
    public function testResolveCookieName(mixed $configured, bool $secure, string $expected): void
    {
        self::assertSame($expected, SessionManager::resolveCookieName($configured, 'MUBLO_sess_1', $secure));
    }

    /** @return iterable<string, array{mixed, bool, string}> */
    public static function names(): iterable
    {
        yield '설정 없음' => [null, true, 'MUBLO_sess_1'];
        yield '빈 값' => ['', true, 'MUBLO_sess_1'];
        yield '쓸 수 없는 문자' => ['bad name;', true, 'MUBLO_sess_1'];
        yield '숫자로 시작' => ['123', true, 'MUBLO_sess_1'];
        yield '문자열 아님' => [['x'], true, 'MUBLO_sess_1'];
        yield 'HTTPS 는 접두사 유지' => ['__Host-site_sess', true, '__Host-site_sess'];
        yield 'HTTP 는 접두사 제거' => ['__Host-site_sess', false, 'site_sess'];
        yield '__Secure- 도 제거' => ['__Secure-site_sess', false, 'site_sess'];
        yield '일반 이름' => [' plain_sess ', false, 'plain_sess'];
    }
}
