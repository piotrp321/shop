<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\Audit\OrderingAudit;
use App\Ordering\Application\Event\IntegrationEvents;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\DiscountCodeRedemptions;
use App\Ordering\Application\Port\StockReservations;
use App\Ordering\Application\Port\UnpaidOrderClaims;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\OrderModifiedConcurrently;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\OrderTransitionNotAllowed;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestRepository;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Domain\StaffTransition;
use App\Ordering\Domain\TrackingNumber;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Domain\Event\DomainEventPublisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Changes the status of an order for a staff member in the transaction of command.bus: the lock of the order, its
 * version, the transition of the domain, the reservation (a shipment commits it by its picking plan, a cancellation releases it; Inventory,
 * nested, before the save, so its flush has nothing of Ordering), the order with its history entry and its event in
 * the outbox, together or not at all. Locks are taken in one order (the order, then Inventory), like the expiry, so
 * concurrent changes with the same version run one after another and the later one is a version conflict, never a
 * reservation in an unexpected state. A failure of Inventory (ReservationNotFound, ReservationStateConflict) is
 * a logic error and is thrown as it is.
 *
 * A cancellation of an unpaid order does what its expiry does (UnpaidOrderExpiration), in the same order: the
 * reservation and the usage of its discount code (Pricing, nested) before the save, the claim of the limit of unpaid
 * orders after it. A payment executed concurrently waits for the lock of the order and finds it cancelled (Payment
 * flags it for a refund); one that came first makes this change a version conflict.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ChangeOrderStatusHandler
{
    public function __construct(
        private OrderRepository $orders,
        private StockReservations $reservations,
        private DomainEventPublisher $events,
        private Clock $clock,
        private DiscountCodeRedemptions $redemptions,
        private UnpaidOrderClaims $unpaidClaims,
        private ReturnRequestRepository $requests,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws OrderNotFound             also for an id that is no UUID
     * @throws OrderModifiedConcurrently the version is not the stored one
     * @throws OrderTransitionNotAllowed
     * @throws InvalidOrderInput         the note or the tracking number of a shipment breaks its rules
     * @throws InvalidReturnQuantities   the returned pieces break the rules of the order or are in an open request
     */
    public function __invoke(ChangeOrderStatus $command): BackofficeOrderView
    {
        $order = StaffOrderLock::lock($this->orders, $command->orderId, $command->expectedVersion);
        $staff = StaffActor::of($command->staffId, $command->staffUsername);
        $now = $this->clock->now();
        $unpaidCancellation = false;
        $statusBefore = $order->status()->value;

        switch ($command->transition) {
            case StaffTransition::Ship:
                $order->ship($staff, $command->note, TrackingNumber::optional($command->trackingNumber), $now);
                $this->reservations->commit($order->id(), $command->picking);
                break;
            case StaffTransition::Deliver:
                $order->deliver($staff, $command->note, $now);
                break;
            case StaffTransition::Cancel:
                $unpaidCancellation = !$order->cancel($staff, $command->note, $now);
                $this->reservations->release($order->id());
                if ($unpaidCancellation) {
                    $this->redemptions->release($order->id());
                }
                break;
            case StaffTransition::Return:
                // Under the lock of the order, which a request of the customer takes too.
                $quantities = ReturnLine::quantities($command->returnLines);
                ReturnRequest::assertNotRequested($order, $this->requests->ofOrder($order->id()), $quantities);
                $order->registerReturn(OrderReturnId::fromString(Uuid::v7()->toRfc4122()), $staff, $command->note, $now, $quantities);
                break;
        }
        $this->orders->save($order);
        if ($unpaidCancellation) {
            $this->unpaidClaims->remove($order->id());
        }
        $events = IntegrationEvents::translate($order->releaseEvents());
        if ([] !== $events) {
            $this->events->publish(...$events);
        }

        $after = ['status' => $order->status()->value, 'transition' => $command->transition->value];
        if (StaffTransition::Ship === $command->transition) {
            $after['trackingNumber'] = $order->trackingNumber()?->toString();
        }
        if (null !== $command->note) {
            $after['note'] = $command->note;
        }
        $change = AuditChange::action(OrderingAudit::order(), $order->id()->toString(), $order->number()->toString(), 'status_changed', ['status' => $statusBefore], $after);
        $this->audit->record(null === $command->permission ? $change : $change->withPermission($command->permission));

        return BackofficeOrderView::of($this->orders->get($order->id()), $now);
    }
}
