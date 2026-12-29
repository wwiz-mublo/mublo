<?php
declare(strict_types=1);

namespace Mublo\Plugin\VisitorStats\Dashboard;

use Mublo\Core\Dashboard\AbstractDashboardWidget;
use Mublo\Plugin\VisitorStats\Repository\VisitorDailyRepository;

class VisitorStatsWidget extends AbstractDashboardWidget
{
    private VisitorDailyRepository $dailyRepo;
    private ?int $domainId;

    public function __construct(VisitorDailyRepository $dailyRepo, ?int $domainId = null)
    {
        $this->dailyRepo = $dailyRepo;
        $this->domainId = $domainId;
    }

    public function id(): string
    {
        return 'plugin.visitor_stats';
    }

    public function title(): string
    {
        return '오늘 방문자';
    }

    public function defaultSlot(): int
    {
        return 2;
    }

    public function assets(): array
    {
        return self::chartAssets();
    }

    public function render(): string
    {
        $domainId = $this->domainId ?? 1;
        $days = self::recentDays();
        $dates = array_keys($days);

        try {
            $rows = $this->dailyRepo->getRange($domainId, $dates[0], $dates[count($dates) - 1]);
        } catch (\Throwable $e) {
            return '<div class="text-muted text-center py-3">통계 테이블이 아직 생성되지 않았습니다.</div>';
        }

        $byDate = [];
        foreach ($rows as $row) {
            $byDate[(string) $row['visit_date']] = $row;
        }
        $series = static fn(string $key): array => array_map(
            static fn(string $date): int => (int) ($byDate[$date][$key] ?? 0),
            $dates
        );
        $visitors = $series('total_visitors');
        $pageviews = $series('total_pageviews');
        $newVisitors = $series('new_visitors');

        // 마지막 = 오늘, 그 앞 = 어제
        $card = static fn(string $label, array $values, string $icon, string $pastel): array => [
            'label' => $label,
            'value' => number_format($values[6]),
            'icon' => $icon,
            'pastel' => $pastel,
            'change' => self::changeHtml($values[6], $values[5]),
        ];

        $html = self::statCards([
            $card('방문자', $visitors, 'bi-people-fill', 'pastel-icon-blue'),
            $card('페이지뷰', $pageviews, 'bi-eye-fill', 'pastel-icon-green'),
            $card('신규 방문', $newVisitors, 'bi-person-plus-fill', 'pastel-icon-sky'),
        ]);

        $html .= '<div data-mublo-chart-root>'
            . '<div class="d-flex align-items-center mt-3 mb-1">'
            . '<span class="text-muted" style="font-size:12px">최근 7일 추이</span>'
            . '<div class="btn-group btn-group-sm ms-auto" role="group" aria-label="그래프 항목">'
            . '<button type="button" class="btn btn-outline-secondary py-0 active" data-mublo-chart-view="visitors" aria-pressed="true">방문자</button>'
            . '<button type="button" class="btn btn-outline-secondary py-0" data-mublo-chart-view="pageviews" aria-pressed="false">페이지뷰</button>'
            . '</div></div>'
            . self::chartCanvas([
                'type' => 'line',
                'labels' => array_values($days),
                'view' => 'visitors',
                'views' => [
                    // 신규 방문은 방문자의 일부라 같은 축에 겹쳐 그린다
                    'visitors' => [
                        ['label' => '방문자', 'data' => $visitors, 'color' => '#3b82f6', 'fill' => true],
                        ['label' => '신규 방문', 'data' => $newVisitors, 'color' => '#0ea5e9', 'dashed' => true],
                    ],
                    // 페이지뷰는 방문자의 몇 배라 따로 본다
                    'pageviews' => [
                        ['label' => '페이지뷰', 'data' => $pageviews, 'color' => '#10b981', 'fill' => true],
                    ],
                ],
            ], '최근 7일 방문자·신규 방문·페이지뷰 추이')
            . '</div>';

        return $html;
    }

    /** 어제 대비 증감(값 아래 작은 글씨). 어제가 0 이면 오늘 값이 있을 때만 NEW. */
    private static function changeHtml(int $current, int $prev): string
    {
        if ($prev > 0) {
            $pct = round(($current - $prev) / $prev * 100, 1);
            if ($pct > 0) {
                return '<div class="text-success" style="font-size:11px"><i class="bi bi-arrow-up-short" aria-hidden="true"></i>' . $pct . '% <span class="visually-hidden">어제보다 증가</span></div>';
            }
            if ($pct < 0) {
                return '<div class="text-danger" style="font-size:11px"><i class="bi bi-arrow-down-short" aria-hidden="true"></i>' . abs($pct) . '% <span class="visually-hidden">어제보다 감소</span></div>';
            }
            return '';
        }
        return $current > 0 ? '<div class="text-success" style="font-size:11px">NEW</div>' : '';
    }
}
