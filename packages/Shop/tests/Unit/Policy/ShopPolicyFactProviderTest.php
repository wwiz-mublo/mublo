<?php
declare(strict_types=1);

namespace Tests\Shop\Unit\Policy;

use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyCollection;
use Mublo\Infrastructure\Database\Database;
use Mublo\Packages\Shop\Policy\ShopPolicyFactProvider;
use PHPUnit\Framework\TestCase;

final class ShopPolicyFactProviderTest extends TestCase
{
    /** @var list<array{string, list<mixed>}> */
    private array $queries = [];

    /**
     * @param list<array<string, mixed>> $fields
     * @param list<array<string, mixed>> $couriers
     */
    private function facts(?array $config, array $fields = [], array $couriers = []): PolicyFacts
    {
        $db = $this->createMock(Database::class);
        $db->method('selectOne')->willReturnCallback(function (string $sql, array $params) use ($config) {
            $this->queries[] = [$sql, $params];
            return $config;
        });
        $db->method('select')->willReturnCallback(function (string $sql, array $params) use ($fields, $couriers) {
            $this->queries[] = [$sql, $params];
            return str_contains($sql, 'shop_order_fields') ? $fields : $couriers;
        });

        return (new ShopPolicyFactProvider($db))->policyFacts(7);
    }

    /** @param list<PrivacyCollection> $collections */
    private function find(array $collections, string $purposePrefix): PrivacyCollection
    {
        foreach ($collections as $c) {
            if (str_starts_with($c->purpose, $purposePrefix)) {
                return $c;
            }
        }
        self::fail("collection '{$purposePrefix}' missing");
    }

    public function testDeclaresCommerceWithLegalRetentions(): void
    {
        $facts = $this->facts(['use_point_payment' => 0, 'reward_type' => 'NONE', 'orderer_email_required' => 0]);

        self::assertSame([PolicyFacts::FEATURE_COMMERCE], $facts->features);
        self::assertCount(4, $facts->legalRetentions);
        self::assertSame(['5년', '5년', '3년', '6개월'], array_map(fn ($r) => $r->period, $facts->legalRetentions));
        self::assertSame([], $facts->processors);
        foreach ($this->queries as [, $params]) {
            self::assertSame(7, $params[0]);
        }
    }

    public function testPointsFollowPointPaymentOrReward(): void
    {
        self::assertContains(PolicyFacts::FEATURE_POINTS, $this->facts(['use_point_payment' => 1, 'reward_type' => 'NONE'])->features);
        self::assertContains(PolicyFacts::FEATURE_POINTS, $this->facts(['use_point_payment' => 0, 'reward_type' => 'BASIC'])->features);
        self::assertNotContains(PolicyFacts::FEATURE_POINTS, $this->facts(['use_point_payment' => 0, 'reward_type' => null])->features);
        // 설정 행이 아직 없어도 판매 자체는 알린다
        self::assertSame([PolicyFacts::FEATURE_COMMERCE], $this->facts(null)->features);
    }

    public function testOrdererEmailFollowsSettingAndOrderFieldsAreListed(): void
    {
        $fields = [
            ['field_label' => '개인통관고유부호', 'is_required' => 1],
            ['field_label' => '<b>선물 메시지</b>', 'is_required' => 0],
            ['field_label' => '  ', 'is_required' => 1],
        ];

        $optionalEmail = $this->facts(['orderer_email_required' => 0], $fields);
        $order = $this->find($optionalEmail->collections, '상품 주문·배송, 비회원');
        $optional = $this->find($optionalEmail->collections, '상품 주문·배송(선택');
        self::assertNotContains('주문자 이메일', $order->items);
        self::assertContains('주문자 이메일', $optional->items);
        self::assertContains('개인통관고유부호', $order->items);
        self::assertContains('선물 메시지', $optional->items);
        self::assertFalse($optional->required);

        $requiredEmail = $this->facts(['orderer_email_required' => 1]);
        self::assertContains('주문자 이메일', $this->find($requiredEmail->collections, '상품 주문·배송, 비회원')->items);
    }

    public function testCouriersBecomeDeliveryProcessors(): void
    {
        $facts = $this->facts([], [], [['company_name' => 'CJ대한통운'], ['company_name' => '우체국']]);

        self::assertSame(['CJ대한통운', '우체국'], array_map(fn ($p) => $p->company, $facts->processors));
        self::assertSame('상품 배송', $facts->processors[0]->task);
        $courierQuery = array_values(array_filter($this->queries, fn ($q) => str_contains($q[0], 'shop_shipments')))[0];
        self::assertSame([7, '기타'], $courierQuery[1]);
    }
}
