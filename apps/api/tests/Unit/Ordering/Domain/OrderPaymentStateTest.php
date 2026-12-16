<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Domain;

use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\PaymentId;
use App\Ordering\Domain\PaymentState;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Domain\VariantId;
use App\Tests\Unit\Ordering\OrderExamples;
use PHPUnit\Framework\TestCase;

/**
 * Where the money of an order stands (PaymentState): a pending refund before anything else, then the payment, then the
 * refunds transferred, partly or as a whole.
 */
final class OrderPaymentStateTest extends TestCase
{
    private const string SHOES = '0192f0c4-7c1a-7c4e-9a6e-000000000001';
    private const string FIRST_RETURN = '0192f0c4-7c1a-7c4e-9a6e-0000000000e1';
    private const string SECOND_RETURN = '0192f0c4-7c1a-7c4e-9a6e-0000000000e2';

    public function testANewOrderAwaitsItsPayment(): void
    {
        self::assertSame(PaymentState::Awaiting, OrderExamples::placed()->paymentState());
    }

    public function testAnOrderCancelledBeforeAnyPaymentIsUnpaid(): void
    {
        $expired = OrderExamples::placed();
        $expired->expireUnpaid(new \DateTimeImmutable('2026-11-06 00:00:00+00:00'));
        $cancelled = OrderExamples::placed();
        $cancelled->cancel(self::staff(), 'Klient zrezygnował', self::at('2026-11-05 12:20:00'));

        self::assertSame(PaymentState::Unpaid, $expired->paymentState());
        self::assertSame(PaymentState::Unpaid, $cancelled->paymentState());
        self::assertNull($cancelled->refund());
    }

    public function testAPaidOrderIsPaidTillSomethingGoesBack(): void
    {
        $order = self::paid();
        self::assertSame(PaymentState::Paid, $order->paymentState());

        $order->ship(self::staff(), null, null, self::at('2026-11-06 09:00:00'));
        $order->deliver(self::staff(), null, self::at('2026-11-07 10:00:00'));

        self::assertSame(PaymentState::Paid, $order->paymentState());
    }

    public function testACancellationOfAPaidOrderRefundsItAsAWhole(): void
    {
        $order = self::paid();
        $now = self::at('2026-11-06 09:00:00');
        $announced = $order->cancellationRefund($now);

        $order->cancel(self::staff(), 'Brak towaru', $now);

        self::assertNotNull($announced);
        self::assertEquals($announced, $order->refund());
        self::assertSame(PaymentState::RefundPending, $order->paymentState());
        $order->completeRefund(self::staff(), null, self::at('2026-11-07 09:00:00'));
        self::assertSame(PaymentState::Refunded, $order->paymentState());
    }

    public function testAReturnOfSomeGoodsRefundsTheOrderPartly(): void
    {
        $order = self::delivered();

        $order->registerReturn(self::returnId(self::FIRST_RETURN), self::staff(), 'Jedna para', self::at('2026-11-08 11:00:00'), [new ReturnedQuantity(VariantId::fromString(self::SHOES), 1)]);
        self::assertSame(PaymentState::RefundPending, $order->paymentState());

        $order->completeRefund(self::staff(), null, self::at('2026-11-09 11:00:00'), self::returnId(self::FIRST_RETURN));
        self::assertSame(PaymentState::PartiallyRefunded, $order->paymentState());

        $order->registerReturn(self::returnId(self::SECOND_RETURN), self::staff(), 'Reszta', self::at('2026-11-10 11:00:00'));
        self::assertSame(PaymentState::RefundPending, $order->paymentState(), 'a pending refund comes before the ones transferred');

        $order->completeRefund(self::staff(), null, self::at('2026-11-11 11:00:00'), self::returnId(self::SECOND_RETURN));
        self::assertSame(PaymentState::Refunded, $order->paymentState());
    }

    public function testNoRefundIsAnnouncedForAnUnpaidOrder(): void
    {
        self::assertNull(OrderExamples::placed()->cancellationRefund(self::at('2026-11-05 12:20:00')));
    }

    private static function paid(): Order
    {
        $order = OrderExamples::placed(delivery: OrderExamples::paidDelivery());
        $order->markPaid(PaymentId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000b1'), $order->totals()->gross()->amount(), 'PLN', self::at('2026-11-05 12:10:00'), self::at('2026-11-05 12:10:05'));

        return $order;
    }

    private static function delivered(): Order
    {
        $order = self::paid();
        $order->ship(self::staff(), null, null, self::at('2026-11-06 09:00:00'));
        $order->deliver(self::staff(), null, self::at('2026-11-07 10:00:00'));

        return $order;
    }

    private static function returnId(string $id): OrderReturnId
    {
        return OrderReturnId::fromString($id);
    }

    private static function staff(): StaffActor
    {
        return StaffActor::of('kc-staff-1', 'anna');
    }

    private static function at(string $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable($moment.'+00:00');
    }
}
