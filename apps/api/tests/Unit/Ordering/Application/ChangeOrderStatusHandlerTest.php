<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Application;

use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\ChangeOrderStatusHandler;
use App\Ordering\Application\Command\ChangeTrackingNumber;
use App\Ordering\Application\Command\ChangeTrackingNumberHandler;
use App\Ordering\Application\Command\CompleteRefund;
use App\Ordering\Application\Command\CompleteRefundHandler;
use App\Ordering\Application\Event\OrderReturned;
use App\Ordering\Application\Event\OrderShipped;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Application\View\RefundView;
use App\Ordering\Application\View\StatusChangeView;
use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderCancelled;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderModifiedConcurrently;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\OrderTransitionNotAllowed;
use App\Ordering\Domain\PaymentId;
use App\Ordering\Domain\RefundNotPending;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestId;
use App\Ordering\Domain\StaffTransition;
use App\Ordering\Domain\TrackingNumberNotChangeable;
use App\Shared\Application\Audit\AuditChange;
use App\Tests\Support\Audit\RecordingAuditTrail;
use App\Tests\Unit\Ordering\FixedOrderingClock;
use App\Tests\Unit\Ordering\InMemoryDiscountCodeRedemptions;
use App\Tests\Unit\Ordering\InMemoryReturnRequests;
use App\Tests\Unit\Ordering\InMemorySalesHours;
use App\Tests\Unit\Ordering\InMemoryStockReservations;
use App\Tests\Unit\Ordering\InMemoryUnpaidOrderClaims;
use App\Tests\Unit\Ordering\Journal;
use App\Tests\Unit\Ordering\JournalingEventPublisher;
use App\Tests\Unit\Ordering\OrderExamples;
use App\Tests\Unit\Ordering\VersionedOrders;
use PHPUnit\Framework\TestCase;

/**
 * ChangeOrderStatus and CompleteRefund, the commands of staff, with in-memory ports. The transaction is the bus's;
 * these tests check the steps: the lock of the order first, then the version the staff member saw, the transition,
 * the reservation (committed by a shipment, released by a cancellation) before the save, the events, and the view
 * of the order as saved.
 */
final class ChangeOrderStatusHandlerTest extends TestCase
{
    private const string PAYMENT = '0192f0c4-7c1a-7c4e-9a6e-0000000000b1';
    private const string NOW = '2026-11-06 09:00:00+00:00';
    /** The version of the paid example order: placed (1), paid (2). */
    private const int PAID_VERSION = 2;

    private Journal $journal;
    private VersionedOrders $orders;
    private InMemoryStockReservations $stock;
    private JournalingEventPublisher $events;
    private FixedOrderingClock $clock;
    private InMemoryDiscountCodeRedemptions $redemptions;
    private InMemoryUnpaidOrderClaims $claims;
    private InMemorySalesHours $sales;
    private InMemoryReturnRequests $requests;
    private RecordingAuditTrail $audit;

    protected function setUp(): void
    {
        $this->journal = new Journal();
        $this->orders = new VersionedOrders();
        $this->orders->add(OrderExamples::placed());
        $this->orders->changeElsewhere(self::orderId(), static fn (Order $order) => $order->markPaid(PaymentId::fromString(self::PAYMENT), OrderExamples::TOTAL, 'PLN', new \DateTimeImmutable('2026-11-05 12:10:00+00:00'), new \DateTimeImmutable('2026-11-05 12:10:05+00:00')));
        $this->orders->saved = [];
        $this->stock = new InMemoryStockReservations($this->journal);
        $this->events = new JournalingEventPublisher($this->journal);
        $this->clock = new FixedOrderingClock(new \DateTimeImmutable(self::NOW));
        $this->redemptions = new InMemoryDiscountCodeRedemptions($this->journal);
        $this->claims = new InMemoryUnpaidOrderClaims($this->journal);
        $this->requests = new InMemoryReturnRequests();
        $this->sales = new InMemorySalesHours();
        $this->audit = new RecordingAuditTrail();
    }

    public function testShipLocksTheOrderCommitsTheReservationBeforeTheSaveAndReturnsTheSavedOrder(): void
    {
        $view = $this->change(StaffTransition::Ship, self::PAID_VERSION, 'Kurier');

        self::assertSame([OrderExamples::ORDER], $this->orders->locked);
        self::assertSame([OrderExamples::ORDER], $this->stock->committed, 'the reservation has the order id as its key');
        self::assertSame([], $this->stock->released);
        self::assertSame([OrderExamples::ORDER], $this->orders->saved);
        self::assertSame(['commit', 'publish'], $this->journal->calls, 'the reservation first, so the flush of the nested command of Inventory has nothing of Ordering');
        self::assertEquals([new OrderShipped(OrderExamples::ORDER, $this->clock->now)], $this->events->published);

        self::assertSame(OrderStatus::Shipped, $this->order()->status());
        self::assertSame('shipped', $view->status);
        self::assertSame(self::PAID_VERSION + 1, $view->version, 'the version of the saved order');
        self::assertEquals($this->clock->now, $view->shippedAt);
        self::assertSame(['deliver', 'return'], $view->statusTransitions);
        self::assertEquals(new StatusChangeView('paid', 'shipped', $this->clock->now, 'staff', 'kc-staff-1', 'anna', 'Kurier'), $view->history[2]);
        self::assertCount(3, $view->history);
        self::assertNull($view->refund);
    }

    public function testShipWithANumberSavesItAndTrimsIt(): void
    {
        $view = $this->changeHandler()(new ChangeOrderStatus(OrderExamples::ORDER, StaffTransition::Ship, self::PAID_VERSION, null, 'kc-staff-1', 'anna', " JJD-0002\u{00A0}"));

        self::assertSame('JJD-0002', $this->order()->trackingNumber()?->toString());
        self::assertSame('JJD-0002', $view->shipment?->trackingNumber);
        self::assertEquals([new OrderShipped(OrderExamples::ORDER, $this->clock->now)], $this->events->published, 'the event is the same with a number');
    }

    public function testShipWithoutANumberOrWithBlankOneHasNone(): void
    {
        foreach ([null, '', "\u{00A0}"] as $blank) {
            $this->setUp();
            $view = $this->changeHandler()(new ChangeOrderStatus(OrderExamples::ORDER, StaffTransition::Ship, self::PAID_VERSION, null, 'kc-staff-1', 'anna', $blank));

            self::assertNull($this->order()->trackingNumber());
            self::assertNull($view->shipment);
        }
    }

    public function testShipWithANumberOfAWrongShapeChangesNothing(): void
    {
        try {
            $this->changeHandler()(new ChangeOrderStatus(OrderExamples::ORDER, StaffTransition::Ship, self::PAID_VERSION, null, 'kc-staff-1', 'anna', 'Żółć 1'));
            self::fail('Expected InvalidOrderInput.');
        } catch (InvalidOrderInput) {
            $this->addToAssertionCount(1);
        }
        $this->assertNothingChanged();
    }

    public function testChangeTrackingNumberLocksChecksTheVersionAndSavesWithoutEventOrHistory(): void
    {
        $this->change(StaffTransition::Ship, self::PAID_VERSION, null);
        $this->orders->locked = [];
        $this->orders->saved = [];
        $this->events->published = [];
        $this->stock->committed = [];

        $view = $this->trackingHandler()(new ChangeTrackingNumber(OrderExamples::ORDER, self::PAID_VERSION + 1, ' AAA-1 '));

        self::assertSame([OrderExamples::ORDER], $this->orders->locked);
        self::assertSame([OrderExamples::ORDER], $this->orders->saved);
        self::assertSame([], $this->events->published);
        self::assertSame([], $this->stock->committed);
        self::assertSame([], $this->stock->released);
        self::assertSame('AAA-1', $view->shipment?->trackingNumber);
        self::assertSame(self::PAID_VERSION + 2, $view->version);
        self::assertCount(3, $view->history, 'no history entry');
        $entry = $this->lastAudit();
        self::assertSame(['order', 'updated', null, ['trackingNumber' => 'AAA-1']], [$entry->resource->type, $entry->action, $entry->before['trackingNumber'] ?? null, $entry->after]);
    }

    public function testChangeTrackingNumberReplacesAndRemovesTheNumber(): void
    {
        $this->changeHandler()(new ChangeOrderStatus(OrderExamples::ORDER, StaffTransition::Ship, self::PAID_VERSION, null, 'kc-staff-1', 'anna', 'AAA-1'));

        $replaced = $this->trackingHandler()(new ChangeTrackingNumber(OrderExamples::ORDER, self::PAID_VERSION + 1, 'BBB-2'));
        self::assertSame('BBB-2', $replaced->shipment?->trackingNumber);

        $removed = $this->trackingHandler()(new ChangeTrackingNumber(OrderExamples::ORDER, self::PAID_VERSION + 2, "\u{00A0} "));
        self::assertNull($removed->shipment);
        self::assertNull($this->order()->trackingNumber());
    }

    public function testChangeTrackingNumberOfAnOrderThatIsNotShippedChangesNothing(): void
    {
        try {
            $this->trackingHandler()(new ChangeTrackingNumber(OrderExamples::ORDER, self::PAID_VERSION, 'AAA-1'));
            self::fail('Expected TrackingNumberNotChangeable.');
        } catch (TrackingNumberNotChangeable) {
            $this->addToAssertionCount(1);
        }
        $this->assertNothingChanged();
    }

    public function testChangeTrackingNumberWithAStaleVersionIsAConflict(): void
    {
        $this->change(StaffTransition::Ship, self::PAID_VERSION, null);
        $this->orders->saved = [];

        try {
            $this->trackingHandler()(new ChangeTrackingNumber(OrderExamples::ORDER, self::PAID_VERSION, 'AAA-1'));
            self::fail('Expected OrderModifiedConcurrently.');
        } catch (OrderModifiedConcurrently) {
            $this->addToAssertionCount(1);
        }
        self::assertSame([], $this->orders->saved);
        self::assertNull($this->order()->trackingNumber());
    }

    public function testChangeTrackingNumberWithAWrongShapeOrAnUnknownOrderChangesNothing(): void
    {
        $this->change(StaffTransition::Ship, self::PAID_VERSION, null);
        $this->orders->saved = [];

        foreach ([[OrderExamples::ORDER, 'Żółć', InvalidOrderInput::class], ['not-a-uuid', 'AAA-1', OrderNotFound::class], ['0192f0c4-7c1a-7c4e-9a6e-0000000000ff', 'AAA-1', OrderNotFound::class]] as [$id, $number, $expected]) {
            try {
                $this->trackingHandler()(new ChangeTrackingNumber($id, self::PAID_VERSION + 1, $number));
                self::fail('Expected '.$expected.'.');
            } catch (\Throwable $thrown) {
                self::assertInstanceOf($expected, $thrown);
            }
        }
        self::assertSame([], $this->orders->saved);
    }

    public function testCancelReleasesTheReservationAndCreatesTheRefund(): void
    {
        $view = $this->change(StaffTransition::Cancel, self::PAID_VERSION, 'Klient zrezygnował');

        self::assertSame([OrderExamples::ORDER], $this->stock->released);
        self::assertSame([], $this->stock->committed);
        self::assertSame(['release', 'publish'], $this->journal->calls);
        self::assertEquals([new OrderCancelled(OrderExamples::ORDER, 'staff', $this->clock->now)], $this->events->published);
        self::assertSame(['cancelled', 'staff'], [$view->status, $view->cancellationReason]);
        self::assertEquals(new RefundView(OrderExamples::TOTAL, 'PLN', new \DateTimeImmutable('2026-11-20 09:00:00+00:00'), false, null, null, null, null), $view->refund);
        self::assertSame([], $view->statusTransitions);
        self::assertSame(self::PAYMENT, $view->paymentId);
    }

    public function testCancelAndReturnOfAPaidOrderDoNotReleaseTheUsageOfADiscountCodeNorTouchTheClaims(): void
    {
        // Q1: the refund of a paid order is after the discount already, so the usage stays.
        $this->change(StaffTransition::Cancel, self::PAID_VERSION, 'Brak towaru');

        self::assertSame([], $this->redemptions->released);
        self::assertSame(['release', 'publish'], $this->journal->calls);
    }

    public function testCancelOfAnUnpaidOrderDoesWhatItsExpiryDoesWithoutARefund(): void
    {
        $this->orders = new VersionedOrders();
        $this->orders->add(OrderExamples::placed());
        $this->claims->claims[OrderExamples::ORDER] = ['address' => '203.0.113.7', 'identity' => 'email:jan@example.com', 'expiresAt' => new \DateTimeImmutable('2026-11-05 12:35:00+00:00')];
        $this->orders->beforeSave = fn () => $this->journal->record('save');

        $view = $this->change(StaffTransition::Cancel, 1, 'Klient prosi o anulowanie');

        self::assertSame([OrderExamples::ORDER], $this->stock->released);
        self::assertSame([OrderExamples::ORDER], $this->redemptions->released);
        self::assertSame([], $this->claims->claims, 'the claim of the limit of unpaid orders is removed');
        self::assertSame(['release', 'release usage', 'save', 'unclaim', 'publish'], $this->journal->calls, 'as the expiry: the reservation and the usage before the save, the claim after it');
        self::assertEquals([new OrderCancelled(OrderExamples::ORDER, 'staff', $this->clock->now)], $this->events->published);
        self::assertSame(['cancelled', 'staff', null, null], [$view->status, $view->cancellationReason, $view->paidAt, $view->refund]);
        self::assertSame([], $view->statusTransitions);
    }

    public function testDeliverAndReturnLeaveTheReservationAlone(): void
    {
        $this->change(StaffTransition::Ship, self::PAID_VERSION, null);
        $this->stock->committed = [];
        $this->journal->calls = [];
        $this->events->published = [];

        $delivered = $this->change(StaffTransition::Deliver, self::PAID_VERSION + 1, null);
        $returned = $this->change(StaffTransition::Return, self::PAID_VERSION + 2, 'Zwrot towaru');

        self::assertSame(['delivered', 'returned'], [$delivered->status, $returned->status]);
        self::assertSame([], $this->stock->committed);
        self::assertSame([], $this->stock->released);
        self::assertSame(['publish'], $this->journal->calls, 'only the return has an event');
        self::assertCount(1, $returned->returns);
        self::assertEquals([new OrderReturned(OrderExamples::ORDER, $returned->returns[0]->returnId, $this->clock->now)], $this->events->published);
        self::assertNull($returned->refund, 'the refund of a return is the one of the return');
        self::assertSame(OrderExamples::TOTAL, $returned->returns[0]->refund->amount);
    }

    public function testAStaleVersionIsAConflictWithoutAnyChange(): void
    {
        try {
            $this->change(StaffTransition::Ship, self::PAID_VERSION - 1, null);
            self::fail('Expected OrderModifiedConcurrently.');
        } catch (OrderModifiedConcurrently) {
            $this->addToAssertionCount(1);
        }

        $this->assertNothingChanged();
        self::assertSame([OrderExamples::ORDER], $this->orders->locked, 'the version is compared under the lock');
    }

    public function testATransitionOutsideTheTableChangesNothing(): void
    {
        try {
            $this->change(StaffTransition::Return, self::PAID_VERSION, 'Zwrot');
            self::fail('Expected OrderTransitionNotAllowed.');
        } catch (OrderTransitionNotAllowed) {
            $this->addToAssertionCount(1);
        }

        $this->assertNothingChanged();
    }

    public function testAnInvalidNoteChangesNothing(): void
    {
        try {
            $this->change(StaffTransition::Cancel, self::PAID_VERSION, '   ');
            self::fail('Expected InvalidOrderInput.');
        } catch (InvalidOrderInput) {
            $this->addToAssertionCount(1);
        }

        $this->assertNothingChanged();
    }

    public function testAFailureOfInventoryIsThrownAndNothingIsSaved(): void
    {
        $failure = new \RuntimeException('Reservation already released.');
        $this->stock->commitFailure = $failure;

        try {
            $this->change(StaffTransition::Ship, self::PAID_VERSION, null);
            self::fail('Expected the failure of the commit.');
        } catch (\RuntimeException $thrown) {
            self::assertSame($failure, $thrown);
        }
        self::assertSame([], $this->orders->saved);
        self::assertSame([], $this->events->published);
        self::assertSame(OrderStatus::Paid, $this->order()->status());
    }

    public function testAnUnknownOrderOrAnIdThatIsNoUuidIsNotFound(): void
    {
        foreach (['0192f0c4-7c1a-7c4e-9a6e-0000000000ff', 'not-a-uuid'] as $orderId) {
            try {
                $this->changeHandler()(new ChangeOrderStatus($orderId, StaffTransition::Ship, 1, null, 'kc-staff-1', 'anna'));
                self::fail('Expected OrderNotFound for '.$orderId);
            } catch (OrderNotFound) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNothingChanged();
    }

    public function testCompleteRefundCompletesThePendingRefundOnce(): void
    {
        $this->change(StaffTransition::Cancel, self::PAID_VERSION, 'Brak towaru');
        $this->clock->now = new \DateTimeImmutable('2026-11-21 10:00:00+00:00');
        $this->orders->locked = [];
        $this->orders->saved = [];

        $view = $this->refundHandler()(new CompleteRefund(OrderExamples::ORDER, self::PAID_VERSION + 1, 'Przelew', 'kc-staff-2', 'bartek'));

        self::assertSame([OrderExamples::ORDER], $this->orders->locked);
        self::assertSame([OrderExamples::ORDER], $this->orders->saved);
        self::assertSame(self::PAID_VERSION + 2, $view->version);
        self::assertSame('cancelled', $view->status);
        self::assertEquals(new RefundView(OrderExamples::TOTAL, 'PLN', new \DateTimeImmutable('2026-11-20 09:00:00+00:00'), false, $this->clock->now, 'kc-staff-2', 'bartek', 'Przelew'), $view->refund, 'a completed refund is not overdue');
        self::assertCount(3, $view->history, 'no history entry');
        $entry = $this->lastAudit();
        self::assertSame(['refund_completed', ['refundState' => 'pending'], ['refundState' => 'completed', 'refundAmount' => OrderExamples::TOTAL, 'note' => 'Przelew']], [$entry->action, $entry->before, $entry->after]);
        self::assertSame(['changed' => true], $entry->writtenAfter()['note'] ?? null, 'a note is written as a marker');

        try {
            $this->refundHandler()(new CompleteRefund(OrderExamples::ORDER, self::PAID_VERSION + 2, null, 'kc-staff-2', 'bartek'));
            self::fail('Expected RefundNotPending.');
        } catch (RefundNotPending) {
            $this->addToAssertionCount(1);
        }
        self::assertSame([OrderExamples::ORDER], $this->orders->saved, 'saved once');
        self::assertSame([['orderId' => OrderExamples::ORDER, 'returnId' => null]], $this->sales->refunds, 'the refund goes to the sales once');
    }

    public function testCompleteRefundOfAReturnCompletesThatReturnOnly(): void
    {
        $this->change(StaffTransition::Ship, self::PAID_VERSION, null);
        $this->change(StaffTransition::Deliver, self::PAID_VERSION + 1, null);
        $returned = $this->change(StaffTransition::Return, self::PAID_VERSION + 2, 'Zwrot towaru');
        $this->clock->now = new \DateTimeImmutable('2026-11-21 10:00:00+00:00');
        $returnId = $returned->returns[0]->returnId;

        $view = $this->refundHandler()(new CompleteRefund(OrderExamples::ORDER, self::PAID_VERSION + 3, 'Przelew', 'kc-staff-2', 'bartek', $returnId));

        self::assertSame(self::PAID_VERSION + 4, $view->version);
        self::assertSame('kc-staff-2', $view->returns[0]->refund->completedByStaffId);
        self::assertEquals($this->clock->now, $view->returns[0]->refund->completedAt);
        self::assertSame([['orderId' => OrderExamples::ORDER, 'returnId' => $returnId]], $this->sales->refunds);

        try {
            $this->refundHandler()(new CompleteRefund(OrderExamples::ORDER, self::PAID_VERSION + 4, null, 'kc-staff-2', 'bartek', $returnId));
            self::fail('Expected RefundNotPending.');
        } catch (RefundNotPending) {
            $this->addToAssertionCount(1);
        }
    }

    public function testAReturnOfThePiecesOfAnOpenRequestChangesNothing(): void
    {
        $this->change(StaffTransition::Ship, self::PAID_VERSION, null);
        $this->change(StaffTransition::Deliver, self::PAID_VERSION + 1, null);
        $order = $this->orders->get(self::orderId());
        $lines = [new ReturnedQuantity($order->lines()[0]->variantId(), 1)];
        $this->requests->add(ReturnRequest::submit(ReturnRequestId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000f1'), $order, [], 'withdrawal', null, null, $lines, IdempotencyKey::fromString('request-1'), ReturnRequest::fingerprintOf('withdrawal', null, null, $lines), $this->clock->now));
        $this->orders->saved = [];
        $this->events->published = [];

        try {
            $this->change(StaffTransition::Return, self::PAID_VERSION + 2, 'Zwrot towaru');
            self::fail('A return takes the pieces of an open request.');
        } catch (InvalidReturnQuantities) {
            self::assertSame([], $this->orders->saved);
            self::assertSame([], $this->events->published);
        }
    }

    public function testCompleteRefundWithAStaleVersionIsAConflict(): void
    {
        $this->change(StaffTransition::Cancel, self::PAID_VERSION, 'Brak towaru');
        $this->orders->saved = [];

        try {
            $this->refundHandler()(new CompleteRefund(OrderExamples::ORDER, self::PAID_VERSION, null, 'kc-staff-2', 'bartek'));
            self::fail('Expected OrderModifiedConcurrently.');
        } catch (OrderModifiedConcurrently) {
            $this->addToAssertionCount(1);
        }
        self::assertSame([], $this->orders->saved);
        self::assertTrue($this->order()->refund()?->isPending());
    }

    public function testThePendingRefundPastItsDueDateIsOverdueInTheView(): void
    {
        $this->change(StaffTransition::Cancel, self::PAID_VERSION, 'Brak towaru');

        self::assertTrue(BackofficeOrderView::of($this->order(), new \DateTimeImmutable('2026-11-20 09:00:01+00:00'))->refund?->overdue);
        self::assertFalse(BackofficeOrderView::of($this->order(), new \DateTimeImmutable('2026-11-20 09:00:00+00:00'))->refund?->overdue);
    }

    public function testTheViewHasTheWholeOrder(): void
    {
        $view = BackofficeOrderView::of($this->order(), $this->clock->now);

        self::assertSame([OrderExamples::ORDER, 'R-100001', 'paid', self::PAID_VERSION], [$view->orderId, $view->number, $view->status, $view->version]);
        self::assertSame(['jan@example.com', 'Jan Kowalski', '+48600100200'], [$view->email, $view->fullName, $view->phone]);
        self::assertSame(['Długa 1', '00-950', 'Warszawa', 'PL'], [$view->shippingAddress?->street, $view->shippingAddress?->postalCode, $view->shippingAddress?->city, $view->shippingAddress?->country]);
        self::assertCount(2, $view->lines);
        self::assertSame(OrderExamples::TOTAL, $view->totals->gross);
        self::assertEquals(
            [new \DateTimeImmutable(OrderExamples::PLACED_AT), new \DateTimeImmutable(OrderExamples::DEADLINE), new \DateTimeImmutable('2026-11-05 12:10:05+00:00'), null, null, null, null],
            [$view->placedAt, $view->paymentDeadline, $view->paidAt, $view->shippedAt, $view->deliveredAt, $view->cancelledAt, $view->returnedAt],
        );
        self::assertNull($view->cancellationReason);
        self::assertEquals([
            new StatusChangeView(null, 'new', new \DateTimeImmutable(OrderExamples::PLACED_AT), 'customer', null, null, null),
            new StatusChangeView('new', 'paid', new \DateTimeImmutable('2026-11-05 12:10:05+00:00'), 'system', null, null, null),
        ], $view->history);
        self::assertSame(['ship', 'cancel'], $view->statusTransitions);
    }

    private function change(StaffTransition $transition, int $version, ?string $note): BackofficeOrderView
    {
        return $this->changeHandler()(new ChangeOrderStatus(OrderExamples::ORDER, $transition, $version, $note, 'kc-staff-1', 'anna'));
    }

    private function lastAudit(): AuditChange
    {
        $entry = end($this->audit->changes);
        self::assertInstanceOf(AuditChange::class, $entry);

        return $entry;
    }

    private function changeHandler(): ChangeOrderStatusHandler
    {
        return new ChangeOrderStatusHandler($this->orders, $this->stock, $this->events, $this->clock, $this->redemptions, $this->claims, $this->requests, $this->audit);
    }

    private function trackingHandler(): ChangeTrackingNumberHandler
    {
        return new ChangeTrackingNumberHandler($this->orders, $this->clock, $this->audit);
    }

    private function refundHandler(): CompleteRefundHandler
    {
        return new CompleteRefundHandler($this->orders, $this->clock, $this->sales, $this->audit);
    }

    private function order(): Order
    {
        return $this->orders->get(self::orderId());
    }

    private function assertNothingChanged(): void
    {
        self::assertSame([], $this->orders->saved);
        self::assertSame([], $this->stock->committed);
        self::assertSame([], $this->stock->released);
        self::assertSame([], $this->events->published);
        self::assertSame(OrderStatus::Paid, $this->order()->status());
        self::assertSame(self::PAID_VERSION, $this->order()->version());
    }

    private static function orderId(): OrderId
    {
        return OrderId::fromString(OrderExamples::ORDER);
    }
}
