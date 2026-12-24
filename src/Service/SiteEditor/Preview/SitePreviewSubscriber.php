<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Preview;

use Mublo\Core\Event\EventSubscriberInterface;
use Mublo\Core\Event\Rendering\SiteContextReadyEvent;
use Mublo\Service\SiteEditor\SiteEditEngine;

/**
 * 프런트 요청에 미리보기 토큰이 있으면 변경 묶음의 최종 상태로 화면을 그린다.
 *
 *     /?_mublo_site_preview=<토큰>        미리보기 시작(쿠키로 이어서 둘러본다)
 *     /?_mublo_site_preview=off           미리보기 끝내기
 *
 * - 토큰 자체가 권한이다: 도메인에 묶이고 30분 뒤 끝나며, 묶음을 적용·되돌리면 바로 끝난다.
 * - GET·HEAD 만 미리보기로 그린다. 쓰기 요청은 운영 사이트 그대로 처리한다(미리보기 값으로 판정하지 않는다).
 * - 관리자·API 요청에는 쓰지 않는다. 검색 노출과 캐시를 막는다.
 */
final class SitePreviewSubscriber implements EventSubscriberInterface
{
    public const QUERY = '_mublo_site_preview';
    public const COOKIE = 'mublo_site_preview';
    /** 다른 구독자가 Context(스킨·설정)를 읽기 전에 덧씌운다. */
    public const PRIORITY = 1000;

    /** @var callable(string, string, int): void 이름·값·남은 초(0 이하면 지움) */
    private $setCookie;
    /** @var callable(string): void */
    private $header;

    /**
     * @param \Closure(): SiteEditEngine $engine 토큰이 있을 때만 만든다
     * @param \Closure(): SitePreviewOverlayLoader $loader
     */
    public function __construct(
        private readonly \Closure $engine,
        private readonly \Closure $loader,
        ?callable $setCookie = null,
        ?callable $header = null
    ) {
        $this->setCookie = $setCookie ?? static function (string $name, string $value, int $seconds): void {
            if (!headers_sent()) {
                setcookie($name, $value, [
                    'expires' => time() + ($seconds > 0 ? $seconds : -3600),
                    'path' => '/',
                    'httponly' => true,
                    'samesite' => 'Lax',
                    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                ]);
            }
        };
        $this->header = $header ?? static function (string $line): void {
            if (!headers_sent()) {
                header($line);
            }
        };
    }

    public static function getSubscribedEvents(): array
    {
        return [SiteContextReadyEvent::class => ['onSiteContextReady', self::PRIORITY]];
    }

    public function onSiteContextReady(SiteContextReadyEvent $event): void
    {
        $context = $event->getContext();
        $request = $event->getRequest();
        $domainId = $context->getDomainId();
        if ($domainId === null || $context->isAdmin() || $context->isApi()
            || !in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
            return;
        }
        $fromQuery = trim((string) $request->query(self::QUERY, ''));
        if ($fromQuery === 'off') {
            ($this->setCookie)(self::COOKIE, '', 0);
            return;
        }
        $token = $fromQuery !== '' ? $fromQuery : trim((string) $request->cookie(self::COOKIE, ''));
        if ($token === '') {
            return;
        }

        $preview = ($this->engine)()->previewState($domainId, $token);
        $errors = $preview === null ? ['expired'] : ($this->loader)()->load($domainId, $preview['state'], $context);
        if ($errors !== []) {
            if ($fromQuery === '') {
                ($this->setCookie)(self::COOKIE, '', 0);
            }
            return;
        }
        if ($fromQuery !== '') {
            ($this->setCookie)(self::COOKIE, $token, max(1, strtotime($preview['expires_at']) - time()));
        }
        ($this->header)('X-Robots-Tag: noindex, nofollow');
        ($this->header)('Cache-Control: private, no-store');
    }
}
