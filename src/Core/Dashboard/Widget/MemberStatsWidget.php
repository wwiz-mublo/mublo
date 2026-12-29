<?php
declare(strict_types=1);

namespace Mublo\Core\Dashboard\Widget;

use Mublo\Core\Context\Context;
use Mublo\Core\Dashboard\AbstractDashboardWidget;
use Mublo\Repository\Member\MemberRepository;

class MemberStatsWidget extends AbstractDashboardWidget
{
    public function canView(Context $context): bool
    {
        return true;
    }

    /** @var MemberRepository|\Closure(): MemberRepository */
    private MemberRepository|\Closure $memberRepo;
    private \Closure|int|null $domainIdResolver;

    public function __construct(MemberRepository|\Closure $memberRepo, \Closure|int|null $domainId = null)
    {
        $this->memberRepo = $memberRepo;
        $this->domainIdResolver = $domainId;
    }

    private function getDomainId(): ?int
    {
        if ($this->domainIdResolver instanceof \Closure) {
            return ($this->domainIdResolver)();
        }
        return $this->domainIdResolver;
    }

    public function id(): string
    {
        return 'core.member_stats';
    }

    public function title(): string
    {
        return '회원 현황';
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
        $domainId = $this->getDomainId();
        $conditions = $domainId ? ['domain_id' => $domainId] : [];

        $totalMembers = $this->memberRepository()->countBy($conditions);
        $todayCount = $this->countByDate(date('Y-m-d'));
        $monthCount = $this->countSinceDate(date('Y-m-01'));

        $html = self::statCards([
            ['label' => '전체 회원', 'value' => number_format($totalMembers), 'icon' => 'bi-people-fill', 'pastel' => 'pastel-icon-blue'],
            ['label' => '오늘 가입', 'value' => number_format($todayCount), 'icon' => 'bi-person-plus-fill', 'pastel' => 'pastel-icon-green'],
            ['label' => '이번 달 가입', 'value' => number_format($monthCount), 'icon' => 'bi-calendar-check', 'pastel' => 'pastel-icon-sky'],
        ]);

        $days = self::recentDays();
        $counts = $this->countPerDay(array_key_first($days));
        $data = array_map(static fn(string $date): int => $counts[$date] ?? 0, array_keys($days));

        $html .= '<div class="d-flex align-items-center mt-3 mb-1">'
            . '<span class="text-muted" style="font-size:12px">최근 7일 가입</span></div>';
        $html .= self::chartCanvas([
            'type' => 'bar',
            'labels' => array_values($days),
            'legend' => false,
            'datasets' => [['label' => '가입', 'data' => $data, 'color' => '#10b981']],
        ], '최근 7일 일별 가입 회원 수');

        return $html;
    }

    /**
     * $since 부터 오늘까지 날짜별 가입 수. 가입이 없는 날은 빠진다(호출자가 0 으로 채움).
     *
     * @return array<string, int>
     */
    private function countPerDay(string $since): array
    {
        try {
            $sql = 'SELECT DATE(created_at) AS d, COUNT(*) AS n FROM members WHERE created_at >= ?';
            $params = [$since];
            if ($domainId = $this->getDomainId()) {
                $sql .= ' AND domain_id = ?';
                $params[] = $domainId;
            }
            $rows = $this->memberRepository()->getDb()->select($sql . ' GROUP BY DATE(created_at)', $params);
        } catch (\Throwable $e) {
            return [];
        }

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['d']] = (int) $row['n'];
        }
        return $counts;
    }

    private function countByDate(string $date): int
    {
        try {
            $db = $this->memberRepository()->getDb();
            $query = $db->table('members')
                ->whereRaw('DATE(created_at) = ?', [$date]);

            if ($domainId = $this->getDomainId()) {
                $query->where('domain_id', '=', $domainId);
            }

            return $query->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function countSinceDate(string $date): int
    {
        try {
            $db = $this->memberRepository()->getDb();
            $query = $db->table('members')
                ->where('created_at', '>=', $date);

            if ($domainId = $this->getDomainId()) {
                $query->where('domain_id', '=', $domainId);
            }

            return $query->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function memberRepository(): MemberRepository
    {
        if ($this->memberRepo instanceof \Closure) {
            $this->memberRepo = ($this->memberRepo)();
        }
        return $this->memberRepo;
    }
}
