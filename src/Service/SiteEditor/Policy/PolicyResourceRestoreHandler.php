<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Policy;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Service\Member\PolicyService;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * policy 자원을 되돌린다.
 *
 * - 고친 정책: 이전 값(제목·본문·버전·현재 개정본·사용 여부)으로 돌리고 이 묶음이 만든 개정본을 지운다.
 * - 만든 정책: 개정본과 함께 지운다.
 * 둘 다 그 사이 새 개정본에 회원 동의가 생겼으면 거절한다 — 동의 기록은 지울 수 없다.
 * 그 뒤 관리자가 정책을 고쳤으면 엔진이 fingerprint 로 먼저 거절한다.
 */
final class PolicyResourceRestoreHandler implements SiteEditorResourceRestoreHandlerInterface
{
    public function __construct(private readonly PolicyService $policies)
    {
    }

    public function supportsResource(string $resourceType): bool
    {
        return $resourceType === 'policy';
    }

    public function validateRestore(array $snapshot, SiteEditContext $context): array
    {
        $before = $snapshot['before'] ?? null;
        $valid = is_int($snapshot['policy_id'] ?? null) && array_key_exists('before', $snapshot)
            && ($before === null || (is_array($before['values'] ?? null)
                && array_diff(array_keys($before['values']), PolicyOperationHandler::ROW_FIELDS) === []));
        if (!$valid) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, '되돌리기 기록이 손상되었습니다.', (string) ($snapshot['resource_id'] ?? ''));
        }
        return $snapshot;
    }

    public function restore(array $snapshot, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Policy restore must run inside a site mutation context.');
        }
        if (($snapshot['after_fingerprint'] ?? null) === null) {
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        $policyId = (int) $snapshot['policy_id'];
        $resourceId = (string) $snapshot['resource_id'];
        $policy = $this->policies->findById($policyId);
        if ($policy !== null && $policy->getDomainId() !== $context->domainId) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, '다른 사이트의 정책입니다.', $resourceId);
        }

        if ($snapshot['before'] === null) {
            $result = $this->policies->removeForSiteEdit($policyId, $mutation);
        } else {
            if ($policy === null) {
                throw SiteEditRejection::of(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, '고친 정책이 그 뒤 지워졌습니다.', $resourceId);
            }
            $values = $snapshot['before']['values'];
            // 정책 종류·주소는 도구가 바꾸지 않는다.
            unset($values['policy_type'], $values['slug']);
            $result = $this->policies->restoreForSiteEdit($policyId, $values, $mutation);
        }

        if ($result->isFailure()) {
            throw SiteEditRejection::of(
                $result->get('reason') === 'agreements' ? SiteEditErrorCode::RESTORE_RESOURCE_CHANGED : SiteEditErrorCode::OPERATION_FAILED,
                $result->getMessage(),
                $resourceId
            );
        }
        return new SiteEditorOperationResult(['restored' => true]);
    }
}
