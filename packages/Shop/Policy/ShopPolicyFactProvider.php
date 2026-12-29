<?php
declare(strict_types=1);

namespace Mublo\Packages\Shop\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyCollection;
use Mublo\Contract\Policy\PrivacyLegalRetention;
use Mublo\Contract\Policy\PrivacyProcessor;
use Mublo\Infrastructure\Database\Database;

/**
 * 쇼핑몰이 처리하는 개인정보 — 코어 약관·처리방침 표준 초안이 소비한다.
 *
 * 패키지가 켜진 도메인에서만 부팅되므로 등록됐다는 것 자체가 "판매를 한다"는 뜻이다.
 * 주문서 항목은 설정(주문인 이메일 필수, 추가 주문 항목)을 따라가고, 위탁받는 택배사는
 * 이 도메인 주문에서 실제로 송장을 낸 택배사만 적는다(택배사 목록 자체는 전 도메인 공용이고,
 * 이름이 '기타'인 항목은 업체를 알 수 없어 뺀다).
 */
final class ShopPolicyFactProvider implements PolicyFactProviderInterface
{
    private const MAX_COURIERS = 20;

    public function __construct(private readonly Database $db)
    {
    }

    public function policyFacts(int $domainId): PolicyFacts
    {
        $config = $this->db->selectOne(
            'SELECT use_point_payment, reward_type, orderer_email_required FROM shop_config WHERE domain_id = ?',
            [$domainId]
        ) ?? [];

        $features = [PolicyFacts::FEATURE_COMMERCE];
        $reward = strtoupper(trim((string) ($config['reward_type'] ?? '')));
        if (!empty($config['use_point_payment']) || ($reward !== '' && $reward !== 'NONE')) {
            $features[] = PolicyFacts::FEATURE_POINTS;
        }

        return new PolicyFacts(
            features: $features,
            collections: $this->collections($domainId, !empty($config['orderer_email_required'])),
            legalRetentions: [
                new PrivacyLegalRetention('계약 또는 청약철회 등에 관한 기록', '5년', '전자상거래 등에서의 소비자보호에 관한 법률'),
                new PrivacyLegalRetention('대금결제 및 재화 등의 공급에 관한 기록', '5년', '전자상거래 등에서의 소비자보호에 관한 법률'),
                new PrivacyLegalRetention('소비자의 불만 또는 분쟁처리에 관한 기록', '3년', '전자상거래 등에서의 소비자보호에 관한 법률'),
                new PrivacyLegalRetention('표시·광고에 관한 기록', '6개월', '전자상거래 등에서의 소비자보호에 관한 법률'),
            ],
            processors: array_map(
                static fn(string $name): PrivacyProcessor => new PrivacyProcessor($name, '상품 배송'),
                $this->couriers($domainId)
            ),
        );
    }

    /** @return list<PrivacyCollection> */
    private function collections(int $domainId, bool $emailRequired): array
    {
        $required = ['주문자 이름', '주문자 휴대전화번호', '받는 사람 이름', '받는 사람 연락처', '배송 주소'];
        $optional = ['배송 메모'];
        if ($emailRequired) {
            $required[] = '주문자 이메일';
        } else {
            $optional[] = '주문자 이메일';
        }
        foreach ($this->orderFields($domainId) as $field) {
            if ($field['required']) {
                $required[] = $field['label'];
            } else {
                $optional[] = $field['label'];
            }
        }

        $retention = '거래 종료 후 관계 법령이 정한 기간까지';

        return [
            new PrivacyCollection('상품 주문·배송, 비회원 주문 조회', array_values(array_unique($required)), $retention),
            new PrivacyCollection('상품 주문·배송(선택 입력)', array_values(array_unique($optional)), $retention, false),
            new PrivacyCollection('결제 처리와 결제 내역 확인', ['결제 수단', '결제 금액', '결제 승인 정보'], $retention),
            new PrivacyCollection(
                '환불 대금 지급(계좌로 환불받는 경우)',
                ['환불 계좌 은행·번호·예금주'],
                $retention
            ),
            new PrivacyCollection(
                '배송지 목록 저장(회원이 저장한 경우)',
                ['받는 사람 이름', '연락처', '배송 주소'],
                '회원이 삭제하거나 탈퇴할 때까지',
                false
            ),
            new PrivacyCollection(
                '구매후기·상품 문의',
                ['작성자 이름', '후기·문의 내용과 첨부 이미지'],
                '게시물 삭제 시까지',
                false
            ),
        ];
    }

    /** @return list<array{label: string, required: bool}> */
    private function orderFields(int $domainId): array
    {
        $rows = $this->db->select(
            'SELECT field_label, is_required FROM shop_order_fields
              WHERE domain_id = ? AND is_active = 1 AND is_admin_only = 0
              ORDER BY sort_order, field_id',
            [$domainId]
        );

        $fields = [];
        foreach ($rows as $row) {
            $label = trim(strip_tags((string) ($row['field_label'] ?? '')));
            if ($label === '') {
                continue;
            }
            $fields[] = ['label' => mb_substr($label, 0, 100), 'required' => !empty($row['is_required'])];
        }
        return $fields;
    }

    /** @return list<string> */
    private function couriers(int $domainId): array
    {
        $rows = $this->db->select(
            'SELECT DISTINCT c.company_name
               FROM shop_shipments s
               JOIN shop_orders o ON o.order_no = s.order_no
               JOIN shop_delivery_companies c ON c.company_id = s.company_id
              WHERE o.domain_id = ? AND c.company_name <> ?
              ORDER BY c.company_name
              LIMIT ' . self::MAX_COURIERS,
            [$domainId, '기타']
        );

        $names = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['company_name'] ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }
        return $names;
    }
}
