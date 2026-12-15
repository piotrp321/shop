<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\View\BackofficeReturnRequestView;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\ReturnRequestId;
use App\Ordering\Domain\ReturnRequestNotFound;
use App\Ordering\Domain\ReturnRequestRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reads the request and its order as stored, without a lock.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetBackofficeReturnRequestHandler
{
    public function __construct(
        private ReturnRequestRepository $requests,
        private OrderRepository $orders,
        private Clock $clock,
    ) {
    }

    /**
     * @throws ReturnRequestNotFound also for an id that is no UUID
     */
    public function __invoke(GetBackofficeReturnRequest $query): BackofficeReturnRequestView
    {
        try {
            $id = ReturnRequestId::fromString($query->requestId);
        } catch (\InvalidArgumentException) {
            throw new ReturnRequestNotFound();
        }
        $request = $this->requests->get($id);

        return BackofficeReturnRequestView::of($this->orders->get($request->orderId()), $request, $this->clock->now());
    }
}
