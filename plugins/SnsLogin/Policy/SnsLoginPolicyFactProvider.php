<?php
declare(strict_types=1);

namespace Mublo\Plugin\SnsLogin\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyCollection;
use Mublo\Plugin\SnsLogin\Service\SnsLoginConfigService;

/**
 * 소셜 로그인으로 받는 개인정보 — 코어 약관·처리방침 표준 초안이 소비한다.
 *
 * 켜져 있고 키가 갖춰진 제공자만 적는다(SnsLoginConfigService::getEnabledMap 과 같은 판정).
 * 연결 정보는 연결을 끊거나 탈퇴하면 지운다(MemberLifecycleSubscriber 가 제공자 연결을 폐기·정리한다).
 */
final class SnsLoginPolicyFactProvider implements PolicyFactProviderInterface
{
    private const LABELS = ['naver' => '네이버', 'kakao' => '카카오', 'google' => '구글'];

    public function __construct(private readonly SnsLoginConfigService $config)
    {
    }

    public function policyFacts(int $domainId): PolicyFacts
    {
        $names = [];
        foreach ($this->config->getEnabledMap($domainId) as $provider => $enabled) {
            if ($enabled && isset(self::LABELS[$provider])) {
                $names[] = self::LABELS[$provider];
            }
        }
        if ($names === []) {
            return new PolicyFacts();
        }

        return new PolicyFacts(
            collections: [
                new PrivacyCollection(
                    '소셜 로그인(' . implode('·', $names) . ') 계정 연결과 로그인',
                    ['소셜 서비스의 회원 식별값', '소셜 서비스에 등록된 이메일(제공에 동의한 경우)', '로그인 연동 토큰(암호화하여 저장)'],
                    '연결 해제 또는 회원 탈퇴 시까지',
                    false
                ),
            ],
        );
    }
}
