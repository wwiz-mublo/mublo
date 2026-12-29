<?php
declare(strict_types=1);

namespace Mublo\Plugin\Survey\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyCollection;

/**
 * 설문 응답이 남기는 개인정보 — 코어 약관·처리방침 표준 초안이 소비한다.
 *
 * 응답에는 중복 응답을 막으려고 IP 와 (로그인했다면) 회원 번호가 함께 남는다(survey_responses).
 * 설문 문항이 무엇을 묻는지는 운영자가 정하므로 "응답 내용"으로만 적는다.
 */
final class SurveyPolicyFactProvider implements PolicyFactProviderInterface
{
    public function policyFacts(int $domainId): PolicyFacts
    {
        return new PolicyFacts(
            collections: [
                new PrivacyCollection(
                    '설문 참여와 중복 응답 방지',
                    ['설문 응답 내용', '응답 IP 주소', '응답 일시', '회원 번호(로그인한 경우)'],
                    '설문 삭제 시까지',
                    false
                ),
            ],
        );
    }
}
