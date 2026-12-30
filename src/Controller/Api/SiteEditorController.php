<?php
declare(strict_types=1);

namespace Mublo\Controller\Api;

use Mublo\Contract\SiteEditor\SiteEditorAuthenticationException;
use Mublo\Contract\SiteEditor\SiteEditorClientAuthenticatorInterface;
use Mublo\Contract\SiteEditor\SiteEditorClientIdentity;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Core\App\Application;
use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Core\Response\JsonResponse;
use Mublo\Service\AI\AiAssetService;
use Mublo\Service\SiteEditor\Preview\SitePreviewSubscriber;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditEngine;
use Mublo\Service\SiteEditor\SiteEditProtocol;
use Mublo\Service\SiteEditor\SiteSnapshotBuilder;

/**
 * 사이트 편집 HTTP API v1 — 데스크톱 편집 앱 같은 외부 클라이언트가 쓴다.
 *
 * 인증은 코어가 하지 않는다. 확장이 `SiteEditorClientAuthenticatorInterface` 를 ContractRegistry 에 bind 해야
 * 열리고, 없으면 모든 경로가 503 이다. 인증기는 서명·토큰을 검증해 이 요청 도메인에 묶인 identity 를 돌려준다.
 * 쿠키·세션을 쓰지 않으므로 CSRF·세션 미들웨어를 거치지 않는다.
 *
 * 문서: docs/reference/site-editor-protocol.md
 */
final class SiteEditorController
{
    /** validate 몇 번에 한 번 만료 묶음을 정리한다(주기 작업이 없는 호스팅을 위해). */
    private const PURGE_ONE_IN = 50;

    /** @var \Closure(): int */
    private \Closure $roll;

    /** @var \Closure(int): string 요청 본문 원본을 최대 N 바이트까지 읽는다(테스트 주입용). */
    private \Closure $readBody;

    public function __construct(
        private readonly ContractRegistry $contracts,
        private readonly SiteEditEngine $engine,
        private readonly SiteSnapshotBuilder $snapshots,
        ?callable $roll = null,
        private readonly ?AiAssetService $assets = null,
        ?callable $readBody = null
    ) {
        $this->roll = $roll !== null
            ? \Closure::fromCallable($roll)
            : static fn (): int => random_int(1, self::PURGE_ONE_IN);
        $this->readBody = $readBody !== null
            ? \Closure::fromCallable($readBody)
            : static fn (int $max): string => (string) file_get_contents('php://input', false, null, 0, $max);
    }

    /** GET /api/v1/site-editor/capabilities */
    public function capabilities(Request $request, Context $context): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_READ, function (int $domainId, SiteEditorClientIdentity $identity): array {
            $tools = $this->engine->availableTools($domainId, $this->actor());
            $catalog = $this->engine->toolCatalog();
            return [
                'protocol_version' => SiteEditProtocol::VERSION,
                'mublo_version' => Application::VERSION,
                'client_id' => $identity->clientId,
                'scopes' => $identity->scopes,
                'max_operations' => SiteEditProtocol::MAX_OPERATIONS,
                'preview' => ['query' => SitePreviewSubscriber::QUERY, 'ttl_minutes' => SiteEditEngine::PREVIEW_TTL_MINUTES],
                'tools' => array_map(
                    static fn (string $tool, array $options): array => ['tool' => $tool] + $catalog[$tool] + ['options' => $options],
                    array_keys($tools),
                    array_values($tools)
                ),
            ];
        });
    }

    /** GET /api/v1/site-editor/snapshot */
    public function snapshot(Request $request, Context $context): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_READ, fn (int $domainId): array => $this->snapshots->build($domainId, $this->actor()));
    }

    /** GET /api/v1/site-editor/content-items?type=product&q=검색어&limit=20 */
    public function contentItems(Request $request, Context $context): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_READ, fn (int $domainId): array => $this->snapshots->contentItems(
            $domainId,
            (string) $request->query('type', ''),
            mb_substr(trim((string) $request->query('q', '')), 0, 100),
            (int) $request->query('limit', 20)
        ));
    }

    /** GET /api/v1/site-editor/assets — site.images 에 쓸 수 있는 이미지 자료 목록 */
    public function assets(Request $request, Context $context): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_READ, fn (int $domainId): array => [
            'assets' => $this->assets?->listImages($domainId, (int) $request->query('limit', 50)) ?? [],
        ]);
    }

    /**
     * POST /api/v1/site-editor/assets?name=logo.png  (본문 = 이미지 바이트 그대로, multipart 아님)
     *
     * 서명이 본문 원본의 해시를 덮으므로 multipart 대신 원본 바이트를 받는다. 같은 파일은 다시 만들지 않고
     * 기존 자료를 돌려준다(duplicate: true).
     */
    public function uploadAsset(Request $request, Context $context): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_PLAN, function (int $domainId) use ($request): array {
            if ($this->assets === null) {
                throw new SiteEditorOperationRejectedException('OPERATION_FAILED', '이 사이트는 이미지 자료를 받을 수 없습니다.');
            }
            $max = (int) (\Mublo\Core\AiConfig::assets()['max_image_bytes'] ?? 0);
            $bytes = ($this->readBody)($max + 1);
            try {
                return ['asset' => $this->assets->importImage($bytes, (string) $request->query('name', ''), $domainId)];
            } catch (\InvalidArgumentException $e) {
                throw new SiteEditorOperationRejectedException('OPERATION_INVALID', $e->getMessage());
            }
        });
    }

    /** GET /api/v1/site-editor/change-sets?limit=20 */
    public function history(Request $request, Context $context): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_READ, fn (int $domainId): array => [
            'change_sets' => $this->engine->history($domainId, (int) $request->query('limit', 20)),
        ]);
    }

    /** GET /api/v1/site-editor/change-sets/{id} */
    public function changeSet(Request $request, Context $context, array $params): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_READ, fn (int $domainId): array => $this->engine->changeSet($domainId, (string) ($params['id'] ?? '')));
    }

    /** POST /api/v1/site-editor/plans/validate  (본문 = 변경안 JSON) */
    public function validate(Request $request, Context $context): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_PLAN, function (int $domainId) use ($request): array {
            $plan = $request->getJsonInput();
            if (!is_array($plan)) {
                throw new SiteEditorOperationRejectedException('PLAN_SCHEMA_INVALID', '본문은 변경안 JSON 객체여야 합니다.');
            }
            $result = $this->engine->validate($domainId, $plan, $this->actor());
            if (($this->roll)() === 1) {
                $this->engine->purgeExpired();
            }
            return $result;
        });
    }

    /** POST /api/v1/site-editor/change-sets/{id}/preview */
    public function preview(Request $request, Context $context, array $params): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_PLAN, function (int $domainId) use ($params): array {
            $preview = $this->engine->preview($domainId, (string) ($params['id'] ?? ''), $this->actor());
            $preview['preview_url'] = '/?' . SitePreviewSubscriber::QUERY . '=' . $preview['preview_token'];
            return $preview;
        });
    }

    /** POST /api/v1/site-editor/change-sets/{id}/apply */
    public function apply(Request $request, Context $context, array $params): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_APPLY, fn (int $domainId): array => $this->engine->apply($domainId, (string) ($params['id'] ?? ''), $this->actor()));
    }

    /** POST /api/v1/site-editor/change-sets/{id}/restore */
    public function restore(Request $request, Context $context, array $params): JsonResponse
    {
        return $this->run($request, $context, SiteEditProtocol::SCOPE_APPLY, fn (int $domainId): array => $this->engine->restore($domainId, (string) ($params['id'] ?? ''), $this->actor()));
    }

    /**
     * 인증 → scope 확인 → 실행 → 프로토콜 응답.
     *
     * @param callable(int, SiteEditorClientIdentity): array<string, mixed> $work
     */
    private function run(Request $request, Context $context, string $scope, callable $work): JsonResponse
    {
        $domainId = $context->getDomainId();
        if ($domainId === null) {
            return $this->error('DOMAIN_NOT_FOUND', '사이트를 찾을 수 없습니다.', 404);
        }
        if (!$this->contracts->has(SiteEditorClientAuthenticatorInterface::class)) {
            return $this->error('SITE_EDITOR_UNAVAILABLE', '이 사이트는 외부 편집 앱 연결을 켜지 않았습니다.', 503);
        }
        try {
            /** @var SiteEditorClientAuthenticatorInterface $authenticator */
            $authenticator = $this->contracts->resolve(SiteEditorClientAuthenticatorInterface::class);
            $identity = $authenticator->authenticate($request, $context);
        } catch (SiteEditorAuthenticationException $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->statusCode);
        }
        if ($identity->domainId !== $domainId) {
            return $this->error('CLIENT_DOMAIN_MISMATCH', '이 사이트에 쓸 수 없는 인증입니다.', 403);
        }
        if (!$identity->allows($scope)) {
            return $this->error('SCOPE_REQUIRED', "이 요청에는 {$scope} 권한이 필요합니다.", 403);
        }

        try {
            $data = $work($domainId, $identity);
        } catch (SiteEditorOperationRejectedException $e) {
            return $this->error($e->errorCode, $e->getMessage(), SiteEditProtocol::httpStatus($e->errorCode), $e->resourceId);
        }
        return JsonResponse::success($data)->withHeader('Cache-Control', 'no-store');
    }

    private function actor(): SiteEditActor
    {
        // 외부 앱은 회원이 아니고 최고관리자 권한도 없다(include 행 이동 등 불가).
        return SiteEditActor::api();
    }

    private function error(string $code, string $message, int $status, string $resourceId = ''): JsonResponse
    {
        $data = ['error_code' => $code];
        if ($resourceId !== '') {
            $data['resource_id'] = $resourceId;
        }
        return JsonResponse::error($message, $data, $status)->withHeader('Cache-Control', 'no-store');
    }
}
