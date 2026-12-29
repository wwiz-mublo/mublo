<?php
declare(strict_types=1);

namespace Mublo\Plugin\SendonSms\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyProcessor;
use Mublo\Plugin\SendonSms\Service\SendonSmsService;

/**
 * 센드온 SMS 발송을 개인정보 처리 위탁으로 알린다 — 코어 약관·처리방침 표준 초안이 소비한다.
 *
 * 사용 중이고 API 아이디가 있는 도메인에서만 적는다. 테스트 모드여도 곧 실제로 보낼 설정이라 적는다
 * (처리방침은 덜 적기보다 더 적는 쪽이 안전하다).
 */
final class SendonSmsPolicyFactProvider implements PolicyFactProviderInterface
{
    public function __construct(private readonly SendonSmsService $service)
    {
    }

    public function policyFacts(int $domainId): PolicyFacts
    {
        $config = $this->service->getConfig($domainId);
        if (empty($config['is_active']) || trim((string) ($config['api_id'] ?? '')) === '') {
            return new PolicyFacts();
        }

        return new PolicyFacts(
            processors: [new PrivacyProcessor('센드온(Sendon)', '문자(SMS·LMS·MMS) 발송')],
        );
    }
}
