<?php
declare(strict_types=1);

namespace Tests\PayApp\Unit\Policy;

use Mublo\Plugin\PayApp\Policy\PayAppPolicyFactProvider;
use Mublo\Plugin\PayApp\Service\PayAppConfigService;
use PHPUnit\Framework\TestCase;

final class PayAppPolicyFactProviderTest extends TestCase
{
    public function testProcessorOnlyWhenConfigured(): void
    {
        $config = $this->createMock(PayAppConfigService::class);
        $config->method('isConfigured')->willReturnCallback(fn (int $domainId) => $domainId === 7);
        $provider = new PayAppPolicyFactProvider($config);

        self::assertSame([], $provider->policyFacts(8)->processors);
        $processors = $provider->policyFacts(7)->processors;
        self::assertCount(1, $processors);
        self::assertStringContainsString('페이앱', $processors[0]->company);
    }
}
