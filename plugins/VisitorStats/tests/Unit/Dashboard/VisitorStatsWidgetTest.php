<?php
declare(strict_types=1);

namespace Tests\VisitorStats\Unit\Dashboard;

use Mublo\Plugin\VisitorStats\Dashboard\VisitorStatsWidget;
use Mublo\Plugin\VisitorStats\Repository\VisitorDailyRepository;
use PHPUnit\Framework\TestCase;

final class VisitorStatsWidgetTest extends TestCase
{
    public function testCardsCompareWithYesterdayAndChartHasTwoViews(): void
    {
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $repo = $this->createMock(VisitorDailyRepository::class);
        $repo->expects(self::once())->method('getRange')
            ->with(7, date('Y-m-d', strtotime('-6 day')), $today)
            ->willReturn([
                ['visit_date' => $yesterday, 'total_visitors' => 10, 'total_pageviews' => 40, 'new_visitors' => 4],
                ['visit_date' => $today, 'total_visitors' => 15, 'total_pageviews' => 30, 'new_visitors' => 0],
            ]);

        $html = (new VisitorStatsWidget($repo, 7))->render();

        self::assertSame(3, substr_count($html, 'col-sm-4'));
        self::assertStringContainsString('50%', $html);   // 방문자 10 → 15
        self::assertStringContainsString('25%', $html);   // 페이지뷰 40 → 30
        self::assertStringContainsString('data-mublo-chart-view="pageviews"', $html);

        self::assertSame(1, preg_match('/data-mublo-chart="([^"]+)"/', $html, $m));
        $config = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        self::assertSame('line', $config['type']);
        self::assertSame('visitors', $config['view']);
        self::assertSame([0, 0, 0, 0, 0, 10, 15], $config['views']['visitors'][0]['data']);
        self::assertSame([0, 0, 0, 0, 0, 4, 0], $config['views']['visitors'][1]['data']);
        self::assertSame([0, 0, 0, 0, 0, 40, 30], $config['views']['pageviews'][0]['data']);
    }

    public function testMissingTableShowsNotice(): void
    {
        $repo = $this->createMock(VisitorDailyRepository::class);
        $repo->method('getRange')->willThrowException(new \RuntimeException('no table'));

        self::assertStringContainsString('아직 생성되지 않았습니다', (new VisitorStatsWidget($repo, 7))->render());
    }
}
