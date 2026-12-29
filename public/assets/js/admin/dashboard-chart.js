/**
 * 관리자 대시보드 위젯 그래프 (Chart.js 4)
 *
 * 위젯은 그래프를 직접 그리지 않고 canvas 에 설정만 싣는다. 위젯 HTML 안의 인라인
 * 스크립트는 위젯 에셋(Chart.js)보다 먼저 실행되므로, 그리는 일은 에셋으로 함께
 * 실리는 이 파일이 맡는다.
 *
 *   <div data-mublo-chart-root>
 *     <button type="button" data-mublo-chart-view="visitors" aria-pressed="true">방문자</button>
 *     <button type="button" data-mublo-chart-view="pageviews" aria-pressed="false">페이지뷰</button>
 *     <div style="position:relative;height:180px">
 *       <canvas data-mublo-chart='{"type":"line","labels":[...],"view":"visitors",
 *         "views":{"visitors":[{"label":"방문자","data":[...],"color":"#3b82f6","fill":true}], ...}}'></canvas>
 *     </div>
 *   </div>
 *
 * - views 가 없으면 datasets 하나만 그린다({"type":"bar","labels":[],"datasets":[...]}).
 * - 색은 생성 시점에 한 번만 읽지 않는다: data-bs-theme 가 바뀌면 글자·격자 색을 다시 칠한다.
 */
(function () {
    'use strict';

    if (typeof window.Chart === 'undefined') {
        return;
    }

    var charts = [];

    // 라이트에는 --bs-body-color 변수가 없어 계산된 body 색을 쓴다. 격자는 같은 색에 알파.
    function palette() {
        var text = (getComputedStyle(document.body).color || 'rgb(33,37,41)').trim();
        var grid = text.indexOf('rgb(') === 0
            ? text.replace('rgb(', 'rgba(').replace(')', ', 0.12)')
            : 'rgba(33,37,41,0.12)';
        return { text: text, grid: grid };
    }

    function alpha(hex, a) {
        var m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
        if (!m) {
            return hex;
        }
        var n = parseInt(m[1], 16);
        return 'rgba(' + (n >> 16) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
    }

    function datasets(type, list) {
        return (list || []).map(function (d) {
            var color = d.color || '#3b82f6';
            if (type === 'bar') {
                return {
                    label: d.label,
                    data: d.data,
                    backgroundColor: alpha(color, 0.35),
                    borderColor: color,
                    borderWidth: 1.5,
                    borderRadius: 4,
                    maxBarThickness: 28,
                };
            }
            return {
                label: d.label,
                data: d.data,
                borderColor: color,
                backgroundColor: d.fill ? alpha(color, 0.12) : 'transparent',
                fill: !!d.fill,
                borderDash: d.dashed ? [4, 4] : [],
                pointRadius: 3,
                pointBackgroundColor: color,
                cubicInterpolationMode: 'monotone',
            };
        });
    }

    function applyColors(chart, p) {
        chart.options.plugins.legend.labels.color = p.text;
        chart.options.scales.x.grid.color = p.grid;
        chart.options.scales.x.ticks.color = p.text;
        chart.options.scales.y.grid.color = p.grid;
        chart.options.scales.y.ticks.color = p.text;
    }

    function create(canvas) {
        var cfg;
        try {
            cfg = JSON.parse(canvas.getAttribute('data-mublo-chart') || '{}');
        } catch (e) {
            return;
        }
        var type = cfg.type === 'bar' ? 'bar' : 'line';
        var view = cfg.views ? (cfg.view || Object.keys(cfg.views)[0]) : null;
        var p = palette();

        var chart = new window.Chart(canvas, {
            type: type,
            data: {
                labels: cfg.labels || [],
                datasets: datasets(type, view ? cfg.views[view] : cfg.datasets),
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        display: cfg.legend !== false,
                        position: 'bottom',
                        labels: { boxWidth: 12, color: p.text },
                    },
                },
                scales: {
                    x: { grid: { display: false, color: p.grid }, ticks: { color: p.text } },
                    y: { beginAtZero: true, grid: { color: p.grid }, ticks: { color: p.text, precision: 0 } },
                },
            },
        });
        charts.push(chart);

        var root = canvas.closest('[data-mublo-chart-root]');
        if (!root || !cfg.views) {
            return;
        }
        root.addEventListener('click', function (event) {
            var button = event.target.closest('[data-mublo-chart-view]');
            if (!button || !root.contains(button)) {
                return;
            }
            var next = button.getAttribute('data-mublo-chart-view');
            if (!cfg.views[next]) {
                return;
            }
            root.querySelectorAll('[data-mublo-chart-view]').forEach(function (b) {
                var on = b === button;
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
                b.classList.toggle('active', on);
            });
            chart.data.datasets = datasets(type, cfg.views[next]);
            chart.update();
        });
    }

    function init() {
        document.querySelectorAll('canvas[data-mublo-chart]').forEach(function (canvas) {
            if (!canvas.hasAttribute('data-mublo-chart-ready')) {
                canvas.setAttribute('data-mublo-chart-ready', '');
                create(canvas);
            }
        });
    }

    new MutationObserver(function () {
        var p = palette();
        charts.forEach(function (chart) {
            applyColors(chart, p);
            chart.update();
        });
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
