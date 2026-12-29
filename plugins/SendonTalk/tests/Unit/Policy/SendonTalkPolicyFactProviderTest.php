<?php
declare(strict_types=1);

namespace Tests\SendonTalk\Unit\Policy;

use Mublo\Plugin\SendonTalk\Policy\SendonTalkPolicyFactProvider;
use Mublo\Plugin\SendonTalk\Service\SendonTalkService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SendonTalkPolicyFactProviderTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function configs(): array
    {
        return [
            'active with api id' => [['is_active' => 1, 'api_id' => 'abc'], true],
            'inactive' => [['is_active' => 0, 'api_id' => 'abc'], false],
            'no api id' => [['is_active' => 1, 'api_id' => ' '], false],
        ];
    }

    #[DataProvider('configs')]
    public function testProcessorOnlyWhenInUse(array $config, bool $expected): void
    {
        $service = $this->createMock(SendonTalkService::class);
        $service->method('getConfig')->with(7)->willReturn($config);

        $processors = (new SendonTalkPolicyFactProvider($service))->policyFacts(7)->processors;

        self::assertSame($expected ? 1 : 0, count($processors));
        if ($expected) {
            self::assertStringContainsString('센드온', $processors[0]->company);
        }
    }
}
