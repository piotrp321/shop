<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\BackofficeReturnRequestReader;
use App\Ordering\Application\Port\ListedReturnRequest;
use App\Ordering\Application\View\ReturnRequestView;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Shared\Domain\BoundedCount;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The waiting requests are a queue, the oldest first; any other filter lists the newest first. One request more than
 * the page is read: its presence tells there is a next page. The first page carries the bounded total of the filter
 * (counted only when there is a next page).
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListBackofficeReturnRequestsHandler
{
    public function __construct(private BackofficeReturnRequestReader $requests)
    {
    }

    /**
     * @throws InvalidBackofficeOrderCursor
     */
    public function __invoke(ListBackofficeReturnRequests $query): BackofficeReturnRequestList
    {
        $ascending = ReturnRequestStatus::Submitted === $query->status;
        $after = null === $query->after ? null : BackofficeReturnRequestCursor::decode($query->after, $ascending);
        $requests = $this->requests->page($query->status, $query->kind, $after, $query->perPage + 1);
        $next = null;
        if (\count($requests) > $query->perPage) {
            $requests = \array_slice($requests, 0, $query->perPage);
            $next = BackofficeReturnRequestCursor::after($requests[$query->perPage - 1], $ascending)->encode();
            $total = null === $after ? $this->requests->count($query->status, $query->kind) : null;
        } else {
            $total = null === $after ? new BoundedCount(\count($requests), false) : null;
        }

        return new BackofficeReturnRequestList(array_map(static fn (ListedReturnRequest $request): BackofficeReturnRequestListItem => new BackofficeReturnRequestListItem(
            $request->id,
            ReturnRequestView::number($request->orderNumber, $request->sequence),
            $request->orderId,
            $request->orderNumber,
            $request->kind,
            $request->reason,
            $request->pieces,
            $request->submittedAt,
            $request->status,
        ), $requests), $next, $total);
    }
}
