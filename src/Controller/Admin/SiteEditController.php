<?php
declare(strict_types=1);

namespace Mublo\Controller\Admin;

use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Core\Context\Context;
use Mublo\Core\Response\JsonResponse;
use Mublo\Service\Auth\AuthService;
use Mublo\Service\SiteEditor\Planner\SiteEditPlanner;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditEngine;
use Mublo\Service\SiteEditor\SiteEditProtocol;

/**
 * 블록 에디터의 AI 사이트 편집 — 요청 → 변경안·미리보기 → 적용 → 묶음 되돌리기.
 *
 * 주소는 /admin/block-editor/site-edit/* 라 블록 에디터와 같은 관리자 메뉴 권한을 따르고,
 * 블록 에디터 화면처럼 도메인 운영자만 쓴다. AI 호출은 사이트의 AI 설정(운영자 API 키)으로 한다.
 */
final class SiteEditController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly SiteEditPlanner $planner,
        private readonly SiteEditEngine $engine
    ) {
    }

    /** POST /admin/block-editor/site-edit/plan  {prompt, context, asset_ids?, frame?: header|footer} */
    public function plan(array $params, Context $context): JsonResponse
    {
        $request = $context->getRequest();
        return $this->run($context, fn (int $domainId, SiteEditActor $actor): array => $this->planner->plan(
            $domainId,
            $actor,
            (string) $request->json('prompt', ''),
            (string) $request->json('context', ''),
            array_values(array_filter((array) $request->json('asset_ids', []), 'is_int')),
            (string) $request->json('frame', '')
        ));
    }

    /** POST /admin/block-editor/site-edit/apply  {change_set_id} */
    public function apply(array $params, Context $context): JsonResponse
    {
        $id = (string) $context->getRequest()->json('change_set_id', '');
        return $this->run($context, fn (int $domainId, SiteEditActor $actor): array => $this->engine->apply($domainId, $id, $actor));
    }

    /** POST /admin/block-editor/site-edit/restore  {change_set_id} */
    public function restore(array $params, Context $context): JsonResponse
    {
        $id = (string) $context->getRequest()->json('change_set_id', '');
        return $this->run($context, fn (int $domainId, SiteEditActor $actor): array => $this->engine->restore($domainId, $id, $actor));
    }

    /** GET /admin/block-editor/site-edit/history */
    public function history(array $params, Context $context): JsonResponse
    {
        return $this->run($context, fn (int $domainId): array => ['change_sets' => $this->engine->history($domainId, 10)]);
    }

    /** @param callable(int, SiteEditActor): array<string, mixed> $work */
    private function run(Context $context, callable $work): JsonResponse
    {
        $memberId = $this->auth->id();
        if (!$this->auth->canOperateDomain() || $memberId === null || $memberId <= 0) {
            return JsonResponse::forbidden('AI 사이트 편집은 도메인 운영자 이상만 사용할 수 있습니다.');
        }
        $domainId = $context->getDomainId() ?? 1;
        try {
            return JsonResponse::success($work($domainId, SiteEditActor::admin($memberId, $this->auth->isSuper())));
        } catch (SiteEditorOperationRejectedException $e) {
            return JsonResponse::error(
                $e->getMessage(),
                array_filter(['error_code' => $e->errorCode, 'resource_id' => $e->resourceId], static fn (string $v): bool => $v !== ''),
                SiteEditProtocol::httpStatus($e->errorCode)
            );
        } catch (\InvalidArgumentException $e) {
            return JsonResponse::validationError([], $e->getMessage());
        } catch (\RuntimeException $e) {
            return JsonResponse::error($e->getMessage());
        } catch (\Throwable) {
            return JsonResponse::serverError('AI 사이트 편집 요청을 처리하지 못했습니다.');
        }
    }
}
