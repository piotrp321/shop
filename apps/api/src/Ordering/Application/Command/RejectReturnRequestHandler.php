<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\Audit\OrderingAudit;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\View\BackofficeReturnRequestView;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\OrderRepository;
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

/**
 * Rejects a request in the transaction of command.bus: the locks (ReturnRequestLock, the order first, so a rejection
 * and an acceptance of the same request run one after another), the rejection with its reason, the save and
 * ReturnRequestRejected (the email to the customer) in the outbox. The order stays as it is.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RejectReturnRequestHandler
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
     * @throws InvalidOrderInput                 the reason breaks its rules
     */
    public function __invoke(RejectReturnRequest $command): BackofficeReturnRequestView
    {
        [$order, $request] = ReturnRequestLock::lock($this->orders, $this->requests, $command->requestId, $command->expectedVersion);
        $now = $this->clock->now();
        $request->reject(StaffActor::of($command->staffId, $command->staffUsername), $command->reason, $now);
        $this->requests->save($request);
        $this->events->publish(...$request->pullEvents());

        $after = ['status' => $request->status()->value, 'orderNumber' => $order->number()->toString()];
        if (null !== $command->reason) {
            $after['rejectionReason'] = $command->reason;
        }
        $this->audit->record(AuditChange::action(OrderingAudit::returnRequest(), $request->id()->toString(), $order->number()->toString(), 'rejected', ['status' => ReturnRequestStatus::Submitted->value], $after));

        return BackofficeReturnRequestView::of($this->orders->get($request->orderId()), $this->requests->get($request->id()), $now);
    }
}
