<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Application;

use App\Ordering\Application\Event\OrderPlaced;
use App\Ordering\Application\Event\OrderReturned;
use App\Ordering\Application\Event\OrderShipped;
use App\Ordering\Application\EventHandler\NotificationSender;
use App\Ordering\Application\EventHandler\SendAccessLink;
use App\Ordering\Application\EventHandler\SendOrderCancelled;
use App\Ordering\Application\EventHandler\SendOrderConfirmation;
use App\Ordering\Application\EventHandler\SendOrderShipped;
use App\Ordering\Application\EventHandler\SendPaymentReceived;
use App\Ordering\Application\EventHandler\SendReturnReceived;
use App\Ordering\Application\Port\NotificationKind;
use App\Ordering\Domain\GuestOrderEmailCorrected;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderCancelled;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderPaid;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\PaymentId;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Domain\VariantId;
use App\Tests\Support\InMemoryNotificationLedger;
use App\Tests\Unit\Ordering\FixedOrderingClock;
use App\Tests\Unit\Ordering\InMemoryReturnRequests;
use App\Tests\Unit\Ordering\OrderExamples;
use App\Tests\Unit\Ordering\SpyOrderConfirmationMailer;
use App\Tests\Unit\Ordering\SpyOrderStatusMailer;
use App\Tests\Unit\Ordering\VersionedOrders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * SendOrderConfirmation (OrderPlaced), SendPaymentReceived (OrderPaid), SendOrderCancelled (OrderCancelled),
 * SendOrderShipped (OrderShipped) and SendReturnReceived (OrderReturned): each email of an order goes out once, under
 * a claim of its sending (NotificationLedger), and never changes the order.
 */
final class SendOrderEmailsTest extends TestCase
{
    private const string RETURN = '0192f0c4-7c1a-7c4e-9a6e-0000000000e1';
    private const string NOW = '2026-11-05 12:40:00+00:00';

    private VersionedOrders $orders;
    private InMemoryNotificationLedger $notifications;
    private SpyOrderConfirmationMailer $confirmationMailer;
    private SpyOrderStatusMailer $statusMailer;
    private FixedOrderingClock $clock;

    protected function setUp(): void
    {
        $this->orders = new VersionedOrders();
        $this->orders->add(OrderExamples::placed());
        $this->notifications = new InMemoryNotificationLedger();
        $this->confirmationMailer = new SpyOrderConfirmationMailer();
        $this->statusMailer = new SpyOrderStatusMailer();
        $this->clock = new FixedOrderingClock(new \DateTimeImmutable(self::NOW));
    }

    /**
     * @return iterable<string, array{NotificationKind}>
     */
    public static function kinds(): iterable
    {
        yield 'confirmation' => [NotificationKind::Confirmation];
        yield 'payment received' => [NotificationKind::PaymentReceived];
        yield 'order cancelled' => [NotificationKind::Cancelled];
        yield 'order shipped' => [NotificationKind::Shipped];
        yield 'return received' => [NotificationKind::ReturnReceived];
    }

    #[DataProvider('kinds')]
    public function testItSendsTheEmailAndMarksItSentWithoutChangingTheOrder(NotificationKind $kind): void
    {
        $this->changeTheOrderFor($kind);
        $version = $this->stored()->version();
        $this->orders->saved = [];

        $this->handle($kind);

        self::assertSame([$kind->value], $this->sentKinds());
        self::assertSame(OrderExamples::ORDER, $this->sentOrders()[0]->orderId);
        self::assertSame('R-100001', $this->sentOrders()[0]->number);
        self::assertEquals($this->clock->now, $this->notifications->sentAt(self::subjectOf($kind), $kind->value));
        self::assertNull($this->notifications->claimedUntil(self::subjectOf($kind), $kind->value));
        self::assertSame([], $this->orders->saved, 'the order is not saved');
        self::assertSame($version, $this->stored()->version());
        foreach (NotificationKind::cases() as $other) {
            if ($other !== $kind) {
                self::assertNull($this->notifications->sentAt(self::subjectOf($other), $other->value), $other->value);
            }
        }
    }

    #[DataProvider('kinds')]
    public function testAnEmailAlreadySentIsNotSentAgain(NotificationKind $kind): void
    {
        $this->changeTheOrderFor($kind);
        $this->handle($kind);
        $first = $this->clock->now;
        $this->clock->now = $first->modify('+10 minutes');

        $this->handle($kind);

        self::assertCount(1, $this->sentKinds());
        self::assertEquals($first, $this->notifications->sentAt(self::subjectOf($kind), $kind->value));
    }

    #[DataProvider('kinds')]
    public function testAHeldClaimIsRetriedOneSecondAfterTheEndOfTheLease(NotificationKind $kind): void
    {
        $this->changeTheOrderFor($kind);
        // Another handler claimed the sending a minute ago: its lease ends in 4 minutes.
        $this->notifications->claim(self::subjectOf($kind), $kind->value, $this->clock->now->modify('-1 minute'));

        try {
            $this->handle($kind);
            self::fail('Expected RecoverableMessageHandlingException.');
        } catch (RecoverableMessageHandlingException $e) {
            self::assertSame((4 * 60 + 1) * 1000, $e->getRetryDelay());
            self::assertTrue($e->forceRetry(), 'retried however many times it waits');
        }

        self::assertSame([], $this->sentKinds());
        self::assertEquals($this->clock->now->modify('+4 minutes'), $this->notifications->claimedUntil(self::subjectOf($kind), $kind->value), 'the claim of the other handler stays');
        self::assertSame([], $this->notifications->releases);
    }

    #[DataProvider('kinds')]
    public function testAClaimHeldWithAFractionOfASecondIsRetriedAfterTheLease(NotificationKind $kind): void
    {
        $this->changeTheOrderFor($kind);
        $this->notifications->claim(self::subjectOf($kind), $kind->value, new \DateTimeImmutable('2026-11-05 12:36:00+00:00'));
        $this->clock->now = new \DateTimeImmutable('2026-11-05 12:40:59.750+00:00');

        try {
            $this->handle($kind);
            self::fail('Expected RecoverableMessageHandlingException.');
        } catch (RecoverableMessageHandlingException $e) {
            // The lease ends at 12:41:00, the retry comes at 12:41:01.
            self::assertSame(1250, $e->getRetryDelay());
        }
    }

    #[DataProvider('kinds')]
    public function testAnExpiredLeaseSends(NotificationKind $kind): void
    {
        $this->changeTheOrderFor($kind);
        // A handler that claimed the sending 5 minutes ago died before it marked the email sent.
        $this->notifications->claim(self::subjectOf($kind), $kind->value, $this->clock->now->modify('-5 minutes'));

        $this->handle($kind);

        self::assertSame([$kind->value], $this->sentKinds());
        self::assertEquals($this->clock->now, $this->notifications->sentAt(self::subjectOf($kind), $kind->value));
    }

    #[DataProvider('kinds')]
    public function testAFailedSendReleasesTheClaimAndTheRetrySendsOnce(NotificationKind $kind): void
    {
        $this->changeTheOrderFor($kind);
        $this->failTheMailer(new \RuntimeException('SMTP is down'));

        try {
            $this->handle($kind);
            self::fail('Expected the send failure to propagate.');
        } catch (\RuntimeException $e) {
            self::assertSame('SMTP is down', $e->getMessage());
        }
        self::assertNull($this->notifications->sentAt(self::subjectOf($kind), $kind->value));
        self::assertNull($this->notifications->claimedUntil(self::subjectOf($kind), $kind->value), 'released');
        self::assertSame([$kind->value.' '.self::subjectOf($kind)], $this->notifications->releases);

        // The retry, one second later, sends once the transport works again.
        $this->failTheMailer(null);
        $this->clock->now = $this->clock->now->modify('+1 second');
        $this->handle($kind);

        self::assertSame([$kind->value], $this->sentKinds());
        self::assertEquals($this->clock->now, $this->notifications->sentAt(self::subjectOf($kind), $kind->value));
    }

    #[DataProvider('kinds')]
    public function testADeliveryWhileTheSendingIsInProgressSendsNothing(NotificationKind $kind): void
    {
        $this->changeTheOrderFor($kind);
        $concurrent = null;
        // The same event delivered again while the first handler is sending.
        $this->whileSending(function () use ($kind, &$concurrent): void {
            try {
                $this->handle($kind);
            } catch (RecoverableMessageHandlingException $e) {
                $concurrent = $e;
            }
        });

        $this->handle($kind);

        self::assertInstanceOf(RecoverableMessageHandlingException::class, $concurrent);
        self::assertSame([$kind->value], $this->sentKinds());

        // Its retry, after the lease, finds the email sent.
        $this->whileSending(null);
        $this->clock->now = $this->clock->now->modify('+5 minutes 1 second');
        $this->handle($kind);
        self::assertSame([$kind->value], $this->sentKinds());
    }

    #[DataProvider('kinds')]
    public function testAnUnknownOrderIsUnrecoverableAndClaimsNothing(NotificationKind $kind): void
    {
        $unknown = '0192f0c4-7c1a-7c4e-9a6e-0000000000ff';

        try {
            $this->handle($kind, $unknown);
            self::fail('Expected UnrecoverableMessageHandlingException.');
        } catch (UnrecoverableMessageHandlingException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([], $this->sentKinds());
        self::assertFalse($this->notifications->touched($unknown));
    }

    /**
     * An order whose personal data the retention removed (docs/features/privacy/spec.md, P4) has no address to write to:
     * a later event of it (e.g. staff ship it after 30 days) sends nothing and claims nothing, and the message ends.
     */
    #[DataProvider('kinds')]
    public function testAnOrderWithoutPersonalDataSendsNothingAndClaimsNothing(NotificationKind $kind): void
    {
        $this->orders = new VersionedOrders();
        $this->orders->add(OrderExamples::placed(anonymized: true));
        $this->changeTheOrderFor($kind);

        $this->handle($kind);

        self::assertSame([], $this->sentKinds());
        self::assertFalse($this->notifications->touched(OrderExamples::ORDER));
        self::assertFalse($this->notifications->touched(self::RETURN));
    }

    public function testEachReturnOfAnOrderGetsItsOwnEmailOnce(): void
    {
        $staff = StaffActor::of('kc-staff-1', 'anna');
        $secondReturn = '0192f0c4-7c1a-7c4e-9a6e-0000000000e2';
        $this->orders->changeElsewhere(OrderId::fromString(OrderExamples::ORDER), static function (Order $order) use ($staff, $secondReturn): void {
            $order->markPaid(PaymentId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000b1'), OrderExamples::TOTAL, 'PLN', new \DateTimeImmutable('2026-11-05 12:10:00+00:00'), new \DateTimeImmutable('2026-11-05 12:10:05+00:00'));
            $order->ship($staff, null, null, new \DateTimeImmutable('2026-11-05 12:20:00+00:00'));
            $order->deliver($staff, null, new \DateTimeImmutable('2026-11-05 12:25:00+00:00'));
            $order->registerReturn(OrderReturnId::fromString(self::RETURN), $staff, 'Pierwszy', new \DateTimeImmutable('2026-11-05 12:30:00+00:00'), [new ReturnedQuantity(VariantId::fromString('0192f0c4-7c1a-7c4e-9a6e-000000000001'), 1)]);
            $order->registerReturn(OrderReturnId::fromString($secondReturn), $staff, 'Drugi', new \DateTimeImmutable('2026-11-05 12:35:00+00:00'));
        });
        $handler = new SendReturnReceived($this->sender(), $this->statusMailer);

        foreach ([self::RETURN, $secondReturn, self::RETURN, $secondReturn] as $returnId) {
            $handler(new OrderReturned(OrderExamples::ORDER, $returnId, new \DateTimeImmutable('2026-11-05 12:35:00+00:00')));
        }

        self::assertSame(['return_received', 'return_received'], array_map(static fn (array $sent): string => $sent[0], $this->statusMailer->sent));
        self::assertNotNull($this->notifications->sentAt(self::RETURN, NotificationKind::ReturnReceived->value));
        self::assertNotNull($this->notifications->sentAt($secondReturn, NotificationKind::ReturnReceived->value));
    }

    public function testEachCorrectionOfTheAddressOfAGuestOrderSendsTheLinkOnce(): void
    {
        $handler = new SendAccessLink($this->sender(), $this->statusMailer);
        $at = new \DateTimeImmutable('2026-11-05 12:30:00+00:00');

        foreach ([0, 1, 0, 1] as $position) {
            $handler(new GuestOrderEmailCorrected(OrderExamples::ORDER, $position, $at));
        }

        self::assertSame(['access_link', 'access_link'], array_map(static fn (array $sent): string => $sent[0], $this->statusMailer->sent));
        self::assertNotNull($this->notifications->sentAt(OrderExamples::ORDER.'/0', NotificationKind::AccessLink->value));
        self::assertNotNull($this->notifications->sentAt(OrderExamples::ORDER.'/1', NotificationKind::AccessLink->value));
    }

    public function testAReturnTheOrderDoesNotHaveIsUnrecoverableAndClaimsNothing(): void
    {
        $this->changeTheOrderFor(NotificationKind::ReturnReceived);

        try {
            new SendReturnReceived($this->sender(), $this->statusMailer)(new OrderReturned(OrderExamples::ORDER, '0192f0c4-7c1a-7c4e-9a6e-0000000000e9', new \DateTimeImmutable('2026-11-05 12:30:00+00:00')));
            self::fail('Expected UnrecoverableMessageHandlingException.');
        } catch (UnrecoverableMessageHandlingException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([], $this->sentKinds());
        self::assertFalse($this->notifications->touched('0192f0c4-7c1a-7c4e-9a6e-0000000000e9'));
    }

    public function testACancellationByStaffSendsItsOwnEmailOnce(): void
    {
        $this->changeTheOrderFor(NotificationKind::PaymentReceived);
        $this->orders->changeElsewhere(OrderId::fromString(OrderExamples::ORDER), static fn (Order $order) => $order->cancel(StaffActor::of('kc-staff-1', 'anna'), 'Brak towaru', new \DateTimeImmutable('2026-11-05 13:00:00+00:00')));
        $event = new OrderCancelled(OrderExamples::ORDER, 'staff', new \DateTimeImmutable('2026-11-05 13:00:00+00:00'));
        $handler = new SendOrderCancelled($this->sender(), $this->statusMailer);

        $handler($event);
        $handler($event);

        self::assertSame(['order_cancelled_by_staff'], array_map(static fn (array $sent): string => $sent[0], $this->statusMailer->sent), 'one email, not the one about the payment');
        self::assertEquals($this->clock->now, $this->notifications->sentAt(OrderExamples::ORDER, NotificationKind::Cancelled->value));
    }

    public function testACancellationByStaffOfAnUnpaidOrderSendsTheEmailWithoutTheRefund(): void
    {
        $this->orders->changeElsewhere(OrderId::fromString(OrderExamples::ORDER), static fn (Order $order) => $order->cancel(StaffActor::of('kc-staff-1', 'anna'), 'Klient prosi o anulowanie', new \DateTimeImmutable('2026-11-05 12:20:00+00:00')));
        $handler = new SendOrderCancelled($this->sender(), $this->statusMailer);

        $handler(new OrderCancelled(OrderExamples::ORDER, 'staff', new \DateTimeImmutable('2026-11-05 12:20:00+00:00')));

        self::assertSame(['order_cancelled_by_staff_without_refund'], array_map(static fn (array $sent): string => $sent[0], $this->statusMailer->sent));
    }

    /**
     * The ledger of the return emails is keyed by the return, the others by the order: one in-memory ledger serves the
     * three, as the keys differ.
     */
    private function sender(): NotificationSender
    {
        return new NotificationSender($this->orders, new InMemoryReturnRequests(), $this->notifications, $this->notifications, $this->notifications, $this->notifications, $this->clock);
    }

    private static function subjectOf(NotificationKind $kind): string
    {
        return NotificationKind::ReturnReceived === $kind ? self::RETURN : OrderExamples::ORDER;
    }

    private function changeTheOrderFor(NotificationKind $kind): void
    {
        $paid = static fn (Order $order) => $order->markPaid(PaymentId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000b1'), OrderExamples::TOTAL, 'PLN', new \DateTimeImmutable('2026-11-05 12:10:00+00:00'), new \DateTimeImmutable('2026-11-05 12:10:05+00:00'));
        $staff = StaffActor::of('kc-staff-1', 'anna');
        $shipped = static function (Order $order) use ($paid, $staff): void {
            $paid($order);
            $order->ship($staff, null, null, new \DateTimeImmutable('2026-11-05 12:20:00+00:00'));
        };
        $change = match ($kind) {
            NotificationKind::PaymentReceived => $paid,
            NotificationKind::Cancelled => static fn (Order $order) => $order->expireUnpaid(new \DateTimeImmutable('2026-11-05 12:35:00+00:00')),
            NotificationKind::Shipped => $shipped,
            NotificationKind::ReturnReceived => static function (Order $order) use ($shipped, $staff): void {
                $shipped($order);
                $order->registerReturn(OrderReturnId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000e1'), $staff, 'Paczka wróciła', new \DateTimeImmutable('2026-11-05 12:30:00+00:00'));
            },
            default => null,
        };
        if (null !== $change) {
            $this->orders->changeElsewhere(OrderId::fromString(OrderExamples::ORDER), $change);
        }
    }

    private function handle(NotificationKind $kind, string $orderId = OrderExamples::ORDER): void
    {
        $sender = $this->sender();
        match ($kind) {
            NotificationKind::Confirmation => new SendOrderConfirmation($sender, $this->confirmationMailer)(new OrderPlaced($orderId, new \DateTimeImmutable('2026-11-05 12:00:00+00:00'))),
            NotificationKind::PaymentReceived => new SendPaymentReceived($sender, $this->statusMailer)(new OrderPaid($orderId, new \DateTimeImmutable('2026-11-05 12:10:05+00:00'))),
            NotificationKind::Cancelled => new SendOrderCancelled($sender, $this->statusMailer)(new OrderCancelled($orderId, 'payment_timeout', new \DateTimeImmutable('2026-11-05 12:35:00+00:00'))),
            NotificationKind::Shipped => new SendOrderShipped($sender, $this->statusMailer)(new OrderShipped($orderId, new \DateTimeImmutable('2026-11-05 12:20:00+00:00'))),
            NotificationKind::ReturnReceived => new SendReturnReceived($sender, $this->statusMailer)(new OrderReturned($orderId, self::RETURN, new \DateTimeImmutable('2026-11-05 12:30:00+00:00'))),
            NotificationKind::RequestReceived, NotificationKind::RequestRejected, NotificationKind::AccessLink => throw new \LogicException('The emails of the requests are not a kind of this test.'),
        };
    }

    private function failTheMailer(?\Throwable $failure): void
    {
        $this->confirmationMailer->failure = $failure;
        $this->statusMailer->failure = $failure;
    }

    private function whileSending(?\Closure $meanwhile): void
    {
        $this->confirmationMailer->whileSending = $meanwhile;
        $this->statusMailer->whileSending = $meanwhile;
    }

    /**
     * @return list<string> the kinds of the emails sent, in order (`confirmation`, `payment_received`, `cancelled`)
     */
    private function sentKinds(): array
    {
        return [
            ...array_map(static fn (): string => NotificationKind::Confirmation->value, $this->confirmationMailer->sent),
            ...array_map(static fn (array $sent): string => 'order_cancelled' === $sent[0] ? NotificationKind::Cancelled->value : $sent[0], $this->statusMailer->sent),
        ];
    }

    /**
     * @return list<\App\Ordering\Application\View\OrderView>
     */
    private function sentOrders(): array
    {
        return [...$this->confirmationMailer->sent, ...array_map(static fn (array $sent) => $sent[1], $this->statusMailer->sent)];
    }

    private function stored(): Order
    {
        return $this->orders->get(OrderId::fromString(OrderExamples::ORDER));
    }
}
