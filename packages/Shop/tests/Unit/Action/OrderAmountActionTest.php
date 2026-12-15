<?php
/**
 * 주문 상태 액션이 받는 결제 금액 테스트
 *
 * 액션 핸들러는 Order::toArray() 결과의 total_amount 를 읽는다. 주문 배열을 손으로 만들면
 * toArray() 에 키가 빠져도 통과하므로, 반드시 Order 엔티티를 거쳐 이벤트를 만든다.
 */

namespace Tests\Shop\Unit\Action;

use Mublo\Contract\Balance\BalanceGatewayInterface;
use Mublo\Contract\Notification\NotificationGatewayInterface;
use Mublo\Contract\Notification\NotificationSendResult;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Core\Result\Result;
use Mublo\Packages\Shop\Action\NotificationActionHandler;
use Mublo\Packages\Shop\Action\PointActionHandler;
use Mublo\Packages\Shop\Action\PointDeductActionHandler;
use Mublo\Packages\Shop\Entity\Order;
use Mublo\Packages\Shop\Event\OrderStatusChangedEvent;
use Tests\Shop\TestCase;

class OrderAmountActionTest extends TestCase
{
    public function testNotificationReceivesFinalPaymentAmount(): void
    {
        $gateway = $this->createMock(NotificationGatewayInterface::class);
        $gateway->expects($this->once())
            ->method('send')
            ->with('sms', 'order_paid', '01011112222', $this->callback(
                static fn(array $fields): bool => $fields['total_amount'] === 47000
            ))
            ->willReturn(new NotificationSendResult(true));

        $registry = $this->createMock(ContractRegistry::class);
        $registry->method('allMeta')->willReturn(['fake' => ['channels' => ['sms'], 'label' => 'SMS']]);
        $registry->method('get')->willReturn($gateway);

        (new NotificationActionHandler($registry))->execute(
            ['channel' => 'sms', 'template_code' => 'order_paid', 'recipient' => 'orderer'],
            $this->event()
        );
    }

    public function testPercentPointGrantUsesFinalPaymentAmount(): void
    {
        // 47000 * 3% = 1410
        (new PointActionHandler($this->balanceExpecting(1410)))->execute(
            ['amount_type' => 'percent', 'amount' => 3],
            $this->event()
        );
    }

    public function testPercentPointDeductUsesFinalPaymentAmount(): void
    {
        (new PointDeductActionHandler($this->balanceExpecting(-1410)))->execute(
            ['deduct_type' => 'percent', 'amount' => 3],
            $this->event()
        );
    }

    private function balanceExpecting(int $amount): BalanceGatewayInterface
    {
        $balance = $this->createMock(BalanceGatewayInterface::class);
        $balance->expects($this->once())
            ->method('adjust')
            ->with($this->callback(static fn(array $params): bool => $params['amount'] === $amount))
            ->willReturn(Result::success());

        return $balance;
    }

    private function event(): OrderStatusChangedEvent
    {
        $order = Order::fromArray([
            'order_no'        => 'ORD1',
            'domain_id'       => 1,
            'member_id'       => 7,
            'orderer_phone'   => '01011112222',
            'total_price'     => 50000,
            'extra_price'     => 1000,
            'shipping_fee'    => 3000,
            'point_used'      => 2000,
            'coupon_discount' => 5000,
        ]);

        return new OrderStatusChangedEvent('ORD1', 'received', 'paid', '주문접수', '결제완료', null, null, $order->toArray());
    }
}
