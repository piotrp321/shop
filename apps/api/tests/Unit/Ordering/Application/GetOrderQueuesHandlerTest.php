<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Application;

use App\Ordering\Application\Port\BackofficeOrderFilter;
use App\Ordering\Application\Query\GetOrderQueues;
use App\Ordering\Application\Query\GetOrderQueuesHandler;
use App\Ordering\Application\Query\OrderQueues;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Shared\Domain\BoundedCount;
use App\Tests\Unit\Ordering\ArrayOrderQueueCache;
use App\Tests\Unit\Ordering\CountingReturnRequestReader;
use App\Tests\Unit\Ordering\FixedOrderingClock;
use App\Tests\Unit\Ordering\InMemoryBackofficeOrderReader;
use PHPUnit\Framework\TestCase;

/**
 * The queues of the dashboard count with the filters of the lists they link to, up to 1000, and only the ones asked for.
 */
final class GetOrderQueuesHandlerTest extends TestCase
{
    private const string NOW = '2026-11-20 09:00:00+00:00';

    private InMemoryBackofficeOrderReader $reader;
    private CountingReturnRequestReader $requests;
    private ArrayOrderQueueCache $cache;

    protected function setUp(): void
    {
        $this->reader = new InMemoryBackofficeOrderReader();
        $this->requests = new CountingReturnRequestReader();
        $this->cache = new ArrayOrderQueueCache();
    }

    public function testEveryQueueCountsWithTheFilterOfItsListUpToTheLimitOfTheDashboard(): void
    {
        $this->reader->total = new BoundedCount(7, false);

        $queues = $this->handler()(new GetOrderQueues(true, true, true, true));

        self::assertEquals(new OrderQueues(new BoundedCount(7, false), new BoundedCount(7, false), new BoundedCount(7, false), new BoundedCount(7, false)), $queues);
        self::assertEquals([
            [new BackofficeOrderFilter(OrderStatus::Paid, false, null, null), 1000],
            [new BackofficeOrderFilter(OrderStatus::New, false, null, null), 1000],
            [new BackofficeOrderFilter(null, true, null, null), 1000],
            [new BackofficeOrderFilter(null, true, null, null, null, null, null, null, new \DateTimeImmutable(self::NOW)), 1000],
        ], array_map(null, $this->reader->counts, $this->reader->countLimits));
    }

    public function testAQueueNotAskedForIsNullAndNeverCounted(): void
    {
        $queues = $this->handler()(new GetOrderQueues(false, true, false, false));

        self::assertNull($queues->paidToShip);
        self::assertNotNull($queues->awaitingPayment);
        self::assertNull($queues->pendingRefunds);
        self::assertNull($queues->overdueRefunds);
        self::assertCount(1, $this->reader->counts);
    }

    public function testNothingAskedForCountsNothing(): void
    {
        $queues = $this->handler()(new GetOrderQueues(false, false, false, false));

        self::assertEquals(new OrderQueues(null, null, null, null), $queues);
        self::assertSame([], $this->reader->counts);
    }

    /**
     * The complaints past the term: submitted before midnight in Warsaw 14 days before the day of now (2026-11-20 10:00
     * in Warsaw), so one submitted on 5 November has its last day on the 19th and is late on the 20th.
     */
    public function testTheSubmittedReturnRequestsAndTheComplaintsPastTheTermOfTheAnswerAreCountedUpToTheLimit(): void
    {
        $this->requests->total = new BoundedCount(1000, true);

        $queues = $this->handler()(new GetOrderQueues(false, false, false, false, true));

        self::assertEquals(new BoundedCount(1000, true), $queues->returnRequests);
        self::assertEquals(new BoundedCount(1000, true), $queues->overdueComplaints);
        self::assertEquals([
            [ReturnRequestStatus::Submitted, null, 1000, null],
            [ReturnRequestStatus::Submitted, ReturnRequestKind::Complaint, 1000, new \DateTimeImmutable('2026-11-06 00:00:00', new \DateTimeZone('Europe/Warsaw'))],
        ], $this->requests->counts);
        self::assertSame([], $this->reader->counts);
    }

    public function testACountIsTakenFromTheCacheUnderTheKeyOfItsQueue(): void
    {
        $this->reader->total = new BoundedCount(7, false);
        $handler = $this->handler();
        $handler(new GetOrderQueues(true, true, true, true, true));
        $this->reader->total = new BoundedCount(9, false);

        $queues = $handler(new GetOrderQueues(true, true, true, true, true));

        self::assertEquals(new OrderQueues(new BoundedCount(7, false), new BoundedCount(7, false), new BoundedCount(7, false), new BoundedCount(7, false), new BoundedCount(0, false), new BoundedCount(0, false)), $queues);
        self::assertCount(4, $this->reader->counts);
        self::assertCount(2, $this->requests->counts);
        self::assertSame(['paid', 'new', 'pending_refunds', 'overdue_refunds', 'return_requests', 'overdue_complaints'], array_keys($this->cache->counts));
    }

    public function testACappedCountIsPassedOn(): void
    {
        $this->reader->total = new BoundedCount(1000, true);

        $queues = $this->handler()(new GetOrderQueues(true, false, false, false));

        self::assertEquals(new BoundedCount(1000, true), $queues->paidToShip);
    }

    private function handler(): GetOrderQueuesHandler
    {
        return new GetOrderQueuesHandler($this->reader, $this->requests, $this->cache, new FixedOrderingClock(new \DateTimeImmutable(self::NOW)));
    }
}
