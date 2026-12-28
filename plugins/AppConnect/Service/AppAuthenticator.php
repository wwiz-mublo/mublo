<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect\Service;

use Mublo\Contract\Security\SensitiveValueCodecInterface;
use Mublo\Core\Http\Request;
use Mublo\Plugin\AppConnect\AppAuthenticationException;
use Mublo\Plugin\AppConnect\AppIdentity;
use Mublo\Plugin\AppConnect\Repository\AppClientRepository;

/**
 * 외부 앱의 서명 요청을 확인한다. 어떤 API 를 부르는지는 모른다.
 *
 *     X-Mublo-Signature = HMAC-SHA256(비밀값, 시각\nnonce\n메서드\n경로\n본문 sha256) 의 소문자 hex
 *
 * 서명을 확인한 뒤에만 nonce 를 기록한다. 비밀값을 모르는 요청이 테이블을 채우지 못하게 한다.
 */
class AppAuthenticator
{
    public const MAX_CLOCK_SKEW = 300;
    private const TOUCH_INTERVAL = 60;

    /** @var \Closure(): string */
    private readonly \Closure $rawBody;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): string)|null $rawBody 요청 본문 원문
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        private readonly AppClientRepository $clients,
        private readonly SensitiveValueCodecInterface $codec,
        ?\Closure $rawBody = null,
        ?\Closure $clock = null
    ) {
        $this->rawBody = $rawBody ?? static fn (): string => (string) file_get_contents('php://input');
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** @throws AppAuthenticationException */
    public function authenticate(Request $request, int $domainId): AppIdentity
    {
        $clientId = (string) $request->header('X-Mublo-Client', '');
        $timestamp = (string) $request->header('X-Mublo-Timestamp', '');
        $nonce = (string) $request->header('X-Mublo-Nonce', '');
        $signature = (string) $request->header('X-Mublo-Signature', '');
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $clientId) !== 1
            || preg_match('/^\d{10}$/D', $timestamp) !== 1
            || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $nonce) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $signature) !== 1
        ) {
            throw new AppAuthenticationException('AUTH_HEADERS_INVALID', '인증 헤더가 없거나 형식이 맞지 않습니다.');
        }

        $now = ($this->clock)();
        if (abs($now - (int) $timestamp) > self::MAX_CLOCK_SKEW) {
            throw new AppAuthenticationException('REQUEST_STALE', '요청 시각이 사이트 시각과 5분 넘게 다릅니다. 기기의 시계를 확인해 주세요.');
        }

        $client = $this->clients->find($domainId, $clientId);
        if ($client === null) {
            throw new AppAuthenticationException('CLIENT_UNKNOWN', '이 사이트에 등록되지 않은 앱입니다.');
        }
        $secret = (string) $this->codec->decrypt((string) $client['secret_ciphertext']);
        if ($secret === '') {
            // 사이트의 암호화 키가 바뀌면 저장한 비밀값을 읽을 수 없다. 빈 키로 서명을 비교하지 않는다.
            throw new AppAuthenticationException('CLIENT_SECRET_UNREADABLE', '저장된 비밀값을 읽을 수 없습니다. 사이트 관리자에서 앱을 다시 등록해 주세요.');
        }

        $payload = implode("\n", [
            $timestamp,
            $nonce,
            $request->getMethod(),
            $request->getPath(),
            hash('sha256', ($this->rawBody)()),
        ]);
        if (!hash_equals(hash_hmac('sha256', $payload, $secret), $signature)) {
            throw new AppAuthenticationException('SIGNATURE_INVALID', '서명이 맞지 않습니다. 비밀값을 확인해 주세요.');
        }
        if ($client['revoked_at'] !== null) {
            throw new AppAuthenticationException('CLIENT_REVOKED', '사이트 관리자가 이 앱의 연결을 끊었습니다.', 403);
        }
        if (!$this->clients->useNonce($domainId, $clientId, $nonce, (int) $timestamp + self::MAX_CLOCK_SKEW, $now)) {
            throw new AppAuthenticationException('NONCE_REUSED', '이미 처리한 요청입니다.');
        }

        $this->clients->touch(
            $domainId,
            $clientId,
            date('Y-m-d H:i:s', $now),
            date('Y-m-d H:i:s', $now - self::TOUCH_INTERVAL)
        );
        return new AppIdentity($domainId, $clientId, AppClientService::decodeScopes((string) $client['scopes']));
    }
}
