<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\View\ReturnRequestView;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListOrderReturnRequestsHandler
{
    public function __construct(private ReturnRequestRepository $requests)
    {
    }

    /**
     * @return list<ReturnRequestView>
     */
    public function __invoke(ListOrderReturnRequests $query): array
    {
        return array_map(static fn (ReturnRequest $request): ReturnRequestView => ReturnRequestView::of($request, $query->orderNumber), $this->requests->ofOrder(OrderId::fromString($query->orderId)));
    }
}
