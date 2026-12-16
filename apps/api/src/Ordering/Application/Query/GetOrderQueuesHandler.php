<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\BackofficeOrderFilter;
use App\Ordering\Application\Port\BackofficeOrderReader;
use App\Ordering\Application\Port\BackofficeReturnRequestReader;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\OrderQueueCache;
use App\Ordering\Domain\ComplaintAnswerDeadline;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Shared\Domain\BoundedCount;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every queue is the count of the filter of the order list it links to (the status, the pending and the overdue
 * refunds, the submitted requests), so the number and the list agree, on the same indexes as the list. A count is
 * kept for 5 minutes (OrderQueueCache), one per queue, so the numbers may be that late.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetOrderQueuesHandler
{
    /** The dashboard counts up to this many; more is shown as "1000+". */
    public const int LIMIT = 1000;

    public function __construct(
        private BackofficeOrderReader $orders,
        private BackofficeReturnRequestReader $requests,
        private OrderQueueCache $cache,
        private Clock $clock,
    ) {
    }

    public function __invoke(GetOrderQueues $query): OrderQueues
    {
        return new OrderQueues(
            $query->paidToShip ? $this->count('paid', new BackofficeOrderFilter(OrderStatus::Paid, false, null, null)) : null,
            $query->awaitingPayment ? $this->count('new', new BackofficeOrderFilter(OrderStatus::New, false, null, null)) : null,
            $query->pendingRefunds ? $this->count('pending_refunds', new BackofficeOrderFilter(null, true, null, null)) : null,
            $query->overdueRefunds ? $this->cache->get('overdue_refunds', fn (): BoundedCount => $this->orders->count(new BackofficeOrderFilter(null, true, null, null, null, null, null, null, $this->clock->now()), self::LIMIT)) : null,
            $query->returnRequests ? $this->cache->get('return_requests', fn (): BoundedCount => $this->requests->count(ReturnRequestStatus::Submitted, null, self::LIMIT)) : null,
            $query->returnRequests ? $this->cache->get('overdue_complaints', fn (): BoundedCount => $this->requests->count(
                ReturnRequestStatus::Submitted, ReturnRequestKind::Complaint, self::LIMIT, null, ComplaintAnswerDeadline::overdueSubmittedBefore($this->clock->now()),
            )) : null,
        );
    }

    private function count(string $queue, BackofficeOrderFilter $filter): BoundedCount
    {
        return $this->cache->get($queue, fn (): BoundedCount => $this->orders->count($filter, self::LIMIT));
    }
}
