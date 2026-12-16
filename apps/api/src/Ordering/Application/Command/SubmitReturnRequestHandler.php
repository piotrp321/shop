<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\StaffAlerts;
use App\Ordering\Application\View\ReturnRequestView;
use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestId;
use App\Ordering\Domain\ReturnRequestKeyReused;
use App\Ordering\Domain\ReturnRequestRepository;
use App\Ordering\Domain\ReturnRequestWindowClosed;
use App\Shared\Domain\Event\DomainEventPublisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Stores a request of a customer in the transaction of command.bus under the lock of its order (like every command of
 * staff on the order, so a request and a return registered meanwhile see each other): the access to the order, then a
 * repetition of the key of the order (the same content gives the earlier request, another content a conflict), then
 * the rules of ReturnRequest::submit() against the open requests of the order, the request and its event in the outbox.
 * The order and its version stay as they are.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class SubmitReturnRequestHandler
{
    public function __construct(
        private OrderRepository $orders,
        private ReturnRequestRepository $requests,
        private DomainEventPublisher $events,
        private Clock $clock,
        private StaffAlerts $alerts,
    ) {
    }

    /**
     * @throws OrderNotFound             also for an id that is no UUID and an order the access does not reach
     * @throws ReturnRequestKeyReused
     * @throws ReturnRequestWindowClosed
     * @throws InvalidOrderInput
     * @throws InvalidReturnQuantities
     */
    public function __invoke(SubmitReturnRequest $command): SubmittedReturnRequest
    {
        try {
            $orderId = OrderId::fromString($command->orderId);
        } catch (\InvalidArgumentException) {
            throw new OrderNotFound();
        }
        $key = IdempotencyKey::fromString($command->idempotencyKey);
        $order = $this->orders->lock($orderId);
        if (!$order->grantsAccess($command->access->claim())) {
            throw new OrderNotFound();
        }
        $lines = ReturnLine::quantities($command->lines);
        $fingerprint = ReturnRequest::fingerprintOf($command->kind, $command->reason, $command->description, $lines);
        $requests = $this->requests->ofOrder($orderId);
        foreach ($requests as $earlier) {
            if ($earlier->idempotencyKey()->toString() === $key->toString()) {
                if (!$earlier->isRepeatedBy($fingerprint)) {
                    throw new ReturnRequestKeyReused();
                }

                return new SubmittedReturnRequest(ReturnRequestView::of($earlier, $order->number()->toString()), true);
            }
        }

        $now = $this->clock->now();
        $request = ReturnRequest::submit(ReturnRequestId::fromString(Uuid::v7()->toRfc4122()), $order, $requests, $command->kind, $command->reason, $command->description, $lines, $key, $fingerprint, $now);
        $this->requests->add($request);
        $view = ReturnRequestView::of($request, $order->number()->toString());
        $this->alerts->returnRequestSubmitted($request->id()->toString(), $view->number, $now);
        $this->events->publish(...$request->pullEvents());

        return new SubmittedReturnRequest($view, false);
    }
}
