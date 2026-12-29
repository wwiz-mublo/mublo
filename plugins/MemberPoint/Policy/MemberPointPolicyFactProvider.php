<?php
declare(strict_types=1);

namespace Mublo\Plugin\MemberPoint\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;

/**
 * 회원 포인트를 쓰는 사이트임을 알린다 — 이용약관 표준 초안에 포인트 조항이 들어간다.
 *
 * 포인트 내역은 회원 활동 기록이라 개인정보 항목은 따로 적지 않는다.
 */
final class MemberPointPolicyFactProvider implements PolicyFactProviderInterface
{
    public function policyFacts(int $domainId): PolicyFacts
    {
        return new PolicyFacts(features: [PolicyFacts::FEATURE_POINTS]);
    }
}
