<?php
declare(strict_types=1);

namespace Tests\SnsLogin\Unit\Policy;

use Mublo\Plugin\SnsLogin\Policy\SnsLoginPolicyFactProvider;
use Mublo\Plugin\SnsLogin\Service\SnsLoginConfigService;
use PHPUnit\Framework\TestCase;

final class SnsLoginPolicyFactProviderTest extends TestCase
{
    private function provider(array $map): SnsLoginPolicyFactProvider
    {
        $config = $this->createMock(SnsLoginConfigService::class);
        $config->method('getEnabledMap')->with(7)->willReturn($map);
        return new SnsLoginPolicyFactProvider($config);
    }

    public function testNothingWhenNoProviderIsEnabled(): void
    {
        $facts = $this->provider(['naver' => false, 'kakao' => false, 'google' => false])->policyFacts(7);

        self::assertSame([], $facts->collections);
    }

    public function testEnabledProvidersAreNamed(): void
    {
        $facts = $this->provider(['naver' => true, 'kakao' => false, 'google' => true])->policyFacts(7);

        self::assertCount(1, $facts->collections);
        self::assertStringContainsString('네이버·구글', $facts->collections[0]->purpose);
        self::assertStringNotContainsString('카카오', $facts->collections[0]->purpose);
        self::assertFalse($facts->collections[0]->required);
    }
}
