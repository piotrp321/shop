<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\Audit\OrderingAudit;
use App\Ordering\Application\Event\IntegrationEvents;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\View\BackofficeReturnRequestView;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\OrderTransitionNotAllowed;
use App\Ordering\Domain\ReturnRequestAlreadyDecided;
use App\Ordering\Domain\ReturnRequestModifiedConcurrently;
use App\Ordering\Domain\ReturnRequestNotFound;
use App\Ordering\Domain\ReturnRequestRepository;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Ordering\Domain\StaffActor;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Domain\Event\DomainEventPublisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Accepts a request in the transaction of command.bus with the mechanism of a return from the panel: the locks
 * (ReturnRequestLock), the accepted pieces (at most the requested ones), Order::registerReturn() with the request
 * (its refund, its history entry and OrderReturned: the correction of the invoice and the email of the return), the
 * request accepted with that return, both saved, the events in the outbox, together or not at all.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class AcceptReturnRequestHandler
{
    public function __construct(
        private OrderRepository $orders,
        private ReturnRequestRepository $requests,
        private DomainEventPublisher $events,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws ReturnRequestNotFound             also for an id that is no UUID
     * @throws ReturnRequestModifiedConcurrently the version is not the stored one
     * @throws ReturnRequestAlreadyDecided
     * @throws OrderTransitionNotAllowed         the status of the order allows no return any more
     * @throws InvalidOrderInput                 the note breaks its rules
     * @throws InvalidReturnQuantities           the pieces break the rules of the request or of the order
     */
    public function __invoke(AcceptReturnRequest $command): BackofficeReturnRequestView
    {
        [$order, $request] = ReturnRequestLock::lock($this->orders, $this->requests, $command->requestId, $command->expectedVersion);
        if (!$request->isOpen()) {
            throw new ReturnRequestAlreadyDecided();
        }
        $staff = StaffActor::of($command->staffId, $command->staffUsername);
        $now = $this->clock->now();
        $return = $order->registerReturn(OrderReturnId::fromString(Uuid::v7()->toRfc4122()), $staff, $command->note, $now, $request->acceptedQuantities(ReturnLine::quantities($command->lines)), $request->id()->toString());
        $request->accept($staff, $return->id(), $now);
        $this->orders->save($order);
        $this->requests->save($request);
        $events = IntegrationEvents::translate($order->releaseEvents());
        if ([] !== $events) {
            $this->events->publish(...$events);
        }

        $this->audit->record(AuditChange::action(OrderingAudit::returnRequest(), $request->id()->toString(), $order->number()->toString(), 'accepted', ['status' => ReturnRequestStatus::Submitted->value], ['status' => $request->status()->value, 'orderNumber' => $order->number()->toString(), 'returnId' => $return->id()->toString()]));

        return BackofficeReturnRequestView::of($this->orders->get($request->orderId()), $this->requests->get($request->id()), $now);
    }
}
