<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\BackofficeReturnRequestReader;
use App\Ordering\Domain\ReturnRequestStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The requests in the order of the list (ListBackofficeReturnRequestsHandler): by (submitted_at, id), the waiting ones
 * oldest first, any other filter newest first. The moment of submission is set once, so a request keeps its place while
 * the export runs and is exported at most once (E4); a request decided meanwhile only changes its status. Only the
 * requests submitted at or before the start of the job; one more than the limit is read to tell the end. Nothing is counted.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportReturnRequestsHandler
{
    public function __construct(private BackofficeReturnRequestReader $requests)
    {
    }

    /**
     * @throws InvalidBackofficeOrderCursor a cursor that is not of this export
     */
    public function __invoke(ExportReturnRequests $query): ReturnRequestExportPage
    {
        $ascending = ReturnRequestStatus::Submitted === $query->status;
        $text = $query->cursor['after'] ?? null;
        $after = match (true) {
            null === $query->cursor || [] === $query->cursor => null,
            \is_string($text) => BackofficeReturnRequestCursor::decode($text, $ascending),
            default => throw new InvalidBackofficeOrderCursor(),
        };

        $requests = $this->requests->page($query->status, $query->kind, $after, $query->limit + 1, $query->startedAt, $query->search, $query->customerId);
        $ended = \count($requests) <= $query->limit;
        $requests = \array_slice($requests, 0, $query->limit);
        $last = array_last($requests);
        $cursor = null === $last ? ($query->cursor ?? []) : ['after' => BackofficeReturnRequestCursor::after($last, $ascending)->encode()];

        return new ReturnRequestExportPage($requests, $cursor, $ended);
    }
}
