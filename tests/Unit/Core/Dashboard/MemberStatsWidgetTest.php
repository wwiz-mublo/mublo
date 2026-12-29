<?php
declare(strict_types=1);

namespace Tests\Unit\Core\Dashboard;

use Mublo\Core\Dashboard\Widget\MemberStatsWidget;
use Mublo\Infrastructure\Database\Database;
use Mublo\Repository\Member\MemberRepository;
use PHPUnit\Framework\TestCase;

final class MemberStatsWidgetTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function chartConfig(string $html): array
    {
        self::assertSame(1, preg_match('/data-mublo-chart="([^"]+)"/', $html, $m));
        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
    }

    public function testCardsInOneRowAndSevenDaySignupBars(): void
    {
        $today = date('Y-m-d');
        $twoDaysAgo = date('Y-m-d', strtotime('-2 day'));
        $sixDaysAgo = date('Y-m-d', strtotime('-6 day'));

        $db = $this->createMock(Database::class);
        $db->expects(self::once())->method('select')
            ->with(self::stringContains('GROUP BY DATE(created_at)'), [$sixDaysAgo, 7])
            ->willReturn([['d' => $twoDaysAgo, 'n' => 3], ['d' => $today, 'n' => '1']]);
        $repo = $this->createMock(MemberRepository::class);
        $repo->method('countBy')->willReturn(1234);
        $repo->method('getDb')->willReturn($db);

        $widget = new MemberStatsWidget($repo, 7);
        $html = $widget->render();

        self::assertStringContainsString('<div class="row g-2">', $html);
        self::assertSame(3, substr_count($html, 'col-sm-4'));
        self::assertStringContainsString('1,234', $html);

        $config = self::chartConfig($html);
        self::assertSame('bar', $config['type']);
        self::assertCount(7, $config['labels']);
        self::assertSame('오늘', $config['labels'][6]);
        self::assertSame([0, 0, 0, 0, 3, 0, 1], $config['datasets'][0]['data']);

        $srcs = array_column($widget->assets(), 'src');
        self::assertStringStartsWith('/assets/lib/chartjs/', $srcs[0]);
        self::assertStringStartsWith('/assets/js/admin/dashboard-chart.js', $srcs[1]);
    }

    public function testQueryFailureStillRendersEmptyChart(): void
    {
        $db = $this->createMock(Database::class);
        $db->method('select')->willThrowException(new \RuntimeException('down'));
        $repo = $this->createMock(MemberRepository::class);
        $repo->method('getDb')->willReturn($db);

        $config = self::chartConfig((new MemberStatsWidget($repo, 7))->render());

        self::assertSame([0, 0, 0, 0, 0, 0, 0], $config['datasets'][0]['data']);
    }
}
