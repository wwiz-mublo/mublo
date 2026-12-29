<?php
declare(strict_types=1);

namespace Mublo\Plugin\PayApp\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyProcessor;
use Mublo\Plugin\PayApp\Service\PayAppConfigService;

/**
 * 페이앱 결제 대행을 개인정보 처리 위탁으로 알린다 — 코어 약관·처리방침 표준 초안이 소비한다.
 *
 * 연동 값이 다 있어 실제로 결제를 받을 수 있는 도메인에서만 적는다(PayAppConfigService::isConfigured).
 */
final class PayAppPolicyFactProvider implements PolicyFactProviderInterface
{
    public function __construct(private readonly PayAppConfigService $config)
    {
    }

    public function policyFacts(int $domainId): PolicyFacts
    {
        if (!$this->config->isConfigured($domainId)) {
            return new PolicyFacts();
        }

        return new PolicyFacts(
            processors: [new PrivacyProcessor('페이앱(PayApp)', '결제 처리와 결제 내역 관리')],
        );
    }
}
