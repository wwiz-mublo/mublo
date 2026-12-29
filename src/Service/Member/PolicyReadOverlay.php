<?php
declare(strict_types=1);

namespace Mublo\Service\Member;

use Mublo\Entity\Member\Policy;

/**
 * 사이트 편집 미리보기 동안 약관을 운영 DB 대신 변경안의 최종 값으로 읽게 하는 요청 범위 덮개.
 *
 * PolicyService 의 화면용 읽기(findBySlug·getActiveByDomain·getRegisterPolicies·문서 목록)가 이것을 먼저 본다.
 * 아직 저장되지 않은 새 정책은 음수 임시 ID 로 담는다. 미리보기 요청(GET)에서만 채워지고 쓰기 요청은 운영 값을 쓴다.
 */
final class PolicyReadOverlay
{
    /** @var array<int, array<int, Policy>> domain_id → policy_id → 미리보기 정책 */
    private array $policies = [];

    /** @param list<Policy> $policies */
    public function replace(int $domainId, array $policies): void
    {
        foreach ($policies as $policy) {
            $this->policies[$domainId][$policy->getPolicyId()] = $policy;
        }
    }

    public function has(int $domainId): bool
    {
        return ($this->policies[$domainId] ?? []) !== [];
    }

    public function get(int $domainId, int $policyId): ?Policy
    {
        return $this->policies[$domainId][$policyId] ?? null;
    }

    public function find(int $policyId): ?Policy
    {
        foreach ($this->policies as $byId) {
            if (isset($byId[$policyId])) {
                return $byId[$policyId];
            }
        }
        return null;
    }

    /**
     * 운영 목록에 미리보기 값을 덧씌운다 — 바뀐 것은 바꾸고 새 것은 더한다. 거르기·정렬은 호출자가 한다.
     *
     * @param list<Policy> $live
     * @return list<Policy>
     */
    public function merge(int $domainId, array $live): array
    {
        $overlay = $this->policies[$domainId] ?? [];
        if ($overlay === []) {
            return $live;
        }
        $merged = [];
        foreach ($live as $policy) {
            $merged[$policy->getPolicyId()] = $overlay[$policy->getPolicyId()] ?? $policy;
        }
        foreach ($overlay as $id => $policy) {
            $merged[$id] ??= $policy;
        }
        return array_values($merged);
    }

    public function clear(): void
    {
        $this->policies = [];
    }
}
