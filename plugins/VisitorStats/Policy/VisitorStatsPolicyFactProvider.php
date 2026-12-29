<?php
declare(strict_types=1);

namespace Mublo\Plugin\VisitorStats\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyCollection;
use Mublo\Plugin\VisitorStats\Service\VisitorCollector;

/**
 * 방문자 통계가 남기는 접속 기록 — 코어 약관·처리방침 표준 초안이 소비한다.
 *
 * 방문 기록(plugin_visitor_logs)은 보존 일수가 지나면 수집 중에 차례로 지운다
 * (VisitorCollector::AUTO_PURGE_RETENTION_DAYS). 일·시간별 집계는 개인을 알아볼 수 없는 숫자만 남는다.
 * 지역은 GeoIP 데이터 파일이 있을 때만 IP 에서 추정해 적는다.
 */
final class VisitorStatsPolicyFactProvider implements PolicyFactProviderInterface
{
    public function __construct(private readonly bool $geoAvailable)
    {
    }

    public function policyFacts(int $domainId): PolicyFacts
    {
        $items = ['IP 주소', '브라우저·운영체제·기기 종류', '유입 경로(이전 페이지 주소)', '처음 방문한 페이지와 방문 일시', '회원 번호(로그인한 경우)'];
        if ($this->geoAvailable) {
            $items[] = 'IP 주소로 추정한 국가·도시';
        }

        return new PolicyFacts(
            collections: [
                new PrivacyCollection(
                    '방문 통계 분석과 부정 이용 방지(서비스 이용 과정에서 자동 생성)',
                    $items,
                    '방문일로부터 ' . VisitorCollector::AUTO_PURGE_RETENTION_DAYS . '일(이후 자동 삭제)'
                ),
            ],
        );
    }
}
