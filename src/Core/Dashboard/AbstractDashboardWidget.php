<?php
declare(strict_types=1);

namespace Mublo\Core\Dashboard;

use Mublo\Core\Context\Context;
use Mublo\Core\Rendering\AssetManager;

abstract class AbstractDashboardWidget implements DashboardWidgetInterface
{
    /** 위젯 그래프 에셋 — Chart.js 와 그것을 canvas 설정으로 그리는 공용 스크립트(이 순서로) */
    private const CHART_SCRIPTS = [
        '/assets/lib/chartjs/4.5.1/chart.umd.min.js',
        '/assets/js/admin/dashboard-chart.js',
    ];

    public function assets(): array
    {
        return [];
    }

    public function defaultSlot(): int
    {
        return 2;
    }

    public function canView(Context $context): bool
    {
        return true;
    }

    /**
     * 그래프를 쓰는 위젯의 assets() 가 돌려줄 목록. 컨트롤러가 src 로 중복을 걸러 한 번만 싣는다.
     *
     * @return list<array{type: string, src: string}>
     */
    protected static function chartAssets(): array
    {
        return array_map(
            static fn(string $src): array => ['type' => 'script', 'src' => AssetManager::versionedPath($src)],
            self::CHART_SCRIPTS
        );
    }

    /**
     * 숫자 카드 한 줄(좁은 화면에서는 세로로 쌓인다).
     *
     * @param list<array{label: string, value: string, icon: string, pastel: string, change?: string}> $items
     *        change 는 이미 만든 HTML 조각(값 아래 작은 글씨), 나머지는 일반 텍스트
     */
    protected static function statCards(array $items): string
    {
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $html = '<div class="row g-2">';
        foreach ($items as $item) {
            $html .= '<div class="col-12 col-sm-4">'
                . '<div class="d-flex align-items-center gap-2 rounded-3 p-2 border border-light-subtle h-100">'
                . '<div class="' . $e($item['pastel']) . ' rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width:36px;height:36px">'
                . '<i class="bi ' . $e($item['icon']) . '" style="font-size:15px" aria-hidden="true"></i></div>'
                . '<div style="min-width:0">'
                . '<div class="text-muted text-truncate" style="font-size:12px">' . $e($item['label']) . '</div>'
                . '<div class="fw-bold" style="font-size:1.15rem;line-height:1.2">' . $e($item['value']) . '</div>'
                . ($item['change'] ?? '')
                . '</div></div></div>';
        }
        return $html . '</div>';
    }

    /**
     * 그래프 자리. 그리는 일은 chartAssets() 의 공용 스크립트가 한다.
     *
     * @param array<string, mixed> $config {type: bar|line, labels: list<string>, datasets?: list<array>,
     *        views?: array<string, list<array>>, view?: string, legend?: bool}
     *        데이터셋 = {label, data: list<int>, color: '#rrggbb', fill?: bool, dashed?: bool}
     */
    protected static function chartCanvas(array $config, string $ariaLabel, int $height = 180): string
    {
        $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return '<div style="position:relative;height:' . $height . 'px">'
            . '<canvas role="img" aria-label="' . htmlspecialchars($ariaLabel, ENT_QUOTES, 'UTF-8') . '"'
            . ' data-mublo-chart="' . htmlspecialchars((string) $json, ENT_QUOTES, 'UTF-8') . '"></canvas>'
            . '</div>';
    }

    /**
     * 오늘을 끝으로 하는 최근 $days 일 날짜(Y-m-d → 축 이름). 마지막 날은 '오늘'.
     *
     * @return array<string, string>
     */
    protected static function recentDays(int $days = 7, ?int $now = null): array
    {
        $now ??= time();
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $ts = strtotime("-{$i} day", $now);
            $out[date('Y-m-d', $ts)] = $i === 0 ? '오늘' : date('n/j', $ts);
        }
        return $out;
    }
}
