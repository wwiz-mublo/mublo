<?php
declare(strict_types=1);

namespace Tests\VisitorStats\Unit\Policy;

use Mublo\Plugin\VisitorStats\Policy\VisitorStatsPolicyFactProvider;
use Mublo\Plugin\VisitorStats\Service\VisitorCollector;
use PHPUnit\Framework\TestCase;

final class VisitorStatsPolicyFactProviderTest extends TestCase
{
    public function testAccessLogWithRetentionFromCollector(): void
    {
        $collection = (new VisitorStatsPolicyFactProvider(false))->policyFacts(7)->collections[0];

        self::assertContains('IP 주소', $collection->items);
        self::assertStringContainsString(VisitorCollector::AUTO_PURGE_RETENTION_DAYS . '일', $collection->retention);
        self::assertNotContains('IP 주소로 추정한 국가·도시', $collection->items);
    }

    public function testGeoItemOnlyWhenGeoIpIsAvailable(): void
    {
        $collection = (new VisitorStatsPolicyFactProvider(true))->policyFacts(7)->collections[0];

        self::assertContains('IP 주소로 추정한 국가·도시', $collection->items);
    }
}
