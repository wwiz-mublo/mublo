<?php
declare(strict_types=1);

namespace Tests\AppConnect\Unit;

use Mublo\Contract\Security\SensitiveValueCodecInterface;
use Mublo\Core\Http\Request;
use Mublo\Plugin\AppConnect\AppAuthenticationException;
use Mublo\Plugin\AppConnect\AppIdentity;
use Mublo\Plugin\AppConnect\Repository\AppClientRepository;
use Mublo\Plugin\AppConnect\Service\AppAuthenticator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AppAuthenticatorTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private const SECRET = 'test-secret';
    private const NONCE = '0123456789abcdef0123456789abcdef';
    private const PATH = '/api/v1/site-editor/plans/validate';
    private const BODY = '{"schema_version":1}';

    /** @var list<array{int, string, string, int, int}> */
    private array $usedNonces = [];

    /** 앱 구현과 맞춰 볼 고정 값. 바뀌면 이미 배포한 앱의 서명이 모두 거절된다. */
    public function testSignatureVectorIsStable(): void
    {
        $this->assertSame('c4405e795e099d9172ca5f9f4c056c6b950f0635f863903ac1d5b68dc8e37ce6', $this->sign());
    }

    public function testValidRequestReturnsIdentityOfRequestDomain(): void
    {
        $identity = $this->authenticate();

        $this->assertSame(7, $identity->domainId);
        $this->assertSame('app_app', $identity->clientId);
        $this->assertSame(['site_editor.read', 'shop.orders'], $identity->scopes);
        $this->assertSame([[7, 'app_app', self::NONCE, self::NOW + 300, self::NOW]], $this->usedNonces);
    }

    public function testUnreadableScopesGrantNothing(): void
    {
        $this->assertSame([], $this->authenticate(client: ['scopes' => 'broken'])->scopes);
    }

    public function testClockSkewIsAcceptedUpToFiveMinutes(): void
    {
        foreach ([-300, 300] as $offset) {
            $time = (string) (self::NOW + $offset);
            $identity = $this->authenticate(['X-Mublo-Timestamp' => $time, 'X-Mublo-Signature' => $this->sign(timestamp: $time)]);
            $this->assertSame('app_app', $identity->clientId);
        }
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $client
     */
    #[DataProvider('rejections')]
    public function testRejectsAndDoesNotSpendNonce(string $code, int $status, array $headers = [], ?array $client = [], string $body = self::BODY, string $method = 'POST', string $path = self::PATH): void
    {
        try {
            $this->authenticate($headers, $client, $body, $method, $path);
            $this->fail('거절돼야 한다');
        } catch (AppAuthenticationException $e) {
            $this->assertSame($code, $e->errorCode);
            $this->assertSame($status, $e->statusCode);
            $this->assertSame([], $this->usedNonces);
        }
    }

    /** @return iterable<string, array<mixed>> */
    public static function rejections(): iterable
    {
        yield '헤더 없음' => ['AUTH_HEADERS_INVALID', 401, ['X-Mublo-Signature' => '']];
        yield '짧은 nonce' => ['AUTH_HEADERS_INVALID', 401, ['X-Mublo-Nonce' => 'short']];
        yield '숫자가 아닌 시각' => ['AUTH_HEADERS_INVALID', 401, ['X-Mublo-Timestamp' => '2027-01-15']];
        yield '지난 시각' => ['REQUEST_STALE', 401, ['X-Mublo-Timestamp' => (string) (self::NOW - 301)]];
        yield '앞선 시각' => ['REQUEST_STALE', 401, ['X-Mublo-Timestamp' => (string) (self::NOW + 301)]];
        yield '없는 앱' => ['CLIENT_UNKNOWN', 401, [], null];
        yield '잘못된 서명' => ['SIGNATURE_INVALID', 401, ['X-Mublo-Signature' => str_repeat('0', 64)]];
        yield '바뀐 본문' => ['SIGNATURE_INVALID', 401, [], [], '{"schema_version":2}'];
        yield '바뀐 메서드' => ['SIGNATURE_INVALID', 401, [], [], self::BODY, 'GET'];
        yield '바뀐 경로' => ['SIGNATURE_INVALID', 401, [], [], self::BODY, 'POST', '/api/v1/site-editor/snapshot'];
        yield '바뀐 nonce' => ['SIGNATURE_INVALID', 401, ['X-Mublo-Nonce' => str_repeat('f', 32)]];
        yield '읽을 수 없는 비밀값' => ['CLIENT_SECRET_UNREADABLE', 401, ['X-Mublo-Signature' => str_repeat('0', 64)], ['secret_ciphertext' => 'broken']];
        yield '끊은 앱' => ['CLIENT_REVOKED', 403, [], ['revoked_at' => '2027-01-01 00:00:00']];
        yield '끊은 앱이라도 서명이 틀리면 상태를 알리지 않음' => ['SIGNATURE_INVALID', 401, ['X-Mublo-Signature' => str_repeat('0', 64)], ['revoked_at' => '2027-01-01 00:00:00']];
    }

    public function testReusedNonceIsRejected(): void
    {
        $this->expectExceptionObject(new AppAuthenticationException('NONCE_REUSED', '이미 처리한 요청입니다.', 401));
        $this->authenticate(nonceAccepted: false);
    }

    private function sign(string $timestamp = self::NOW . ''): string
    {
        return hash_hmac('sha256', implode("\n", [$timestamp, self::NONCE, 'POST', self::PATH, hash('sha256', self::BODY)]), self::SECRET);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $client
     */
    private function authenticate(
        array $headers = [],
        ?array $client = [],
        string $body = self::BODY,
        string $method = 'POST',
        string $path = self::PATH,
        bool $nonceAccepted = true
    ): AppIdentity {
        $server = [];
        $headers += [
            'X-Mublo-Client' => 'app_app',
            'X-Mublo-Timestamp' => (string) self::NOW,
            'X-Mublo-Nonce' => self::NONCE,
            'X-Mublo-Signature' => $this->sign(),
        ];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = new Request($method, $path, [], [], $server);

        $codec = $this->createStub(SensitiveValueCodecInterface::class);
        $codec->method('decrypt')->willReturnCallback(static fn (string $v): ?string => $v === 'encrypted' ? self::SECRET : null);
        $clients = $this->createStub(AppClientRepository::class);
        $clients->method('find')->willReturnCallback(static fn (int $domainId, string $clientId): ?array => $client === null || $domainId !== 7 || $clientId !== 'app_app'
            ? null
            : $client + ['client_id' => 'app_app', 'scopes' => '["site_editor.read","shop.orders"]', 'secret_ciphertext' => 'encrypted', 'revoked_at' => null]);
        $clients->method('useNonce')->willReturnCallback(function (int $domainId, string $clientId, string $nonce, int $expiresAt, int $now) use ($nonceAccepted): bool {
            $this->usedNonces[] = [$domainId, $clientId, $nonce, $expiresAt, $now];
            return $nonceAccepted;
        });

        return (new AppAuthenticator($clients, $codec, static fn (): string => $body, static fn (): int => self::NOW))
            ->authenticate($request, 7);
    }
}
