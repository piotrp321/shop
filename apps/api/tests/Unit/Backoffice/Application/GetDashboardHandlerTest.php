<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Application;

use App\Backoffice\Application\Port\CatalogCounts;
use App\Backoffice\Application\Port\CatalogStatistics;
use App\Backoffice\Application\Port\KsefRejectionQueue;
use App\Backoffice\Application\Port\OrderQueueCounts;
use App\Backoffice\Application\Port\OrderQueues;
use App\Backoffice\Application\Port\PaymentRefundQueue;
use App\Backoffice\Application\Port\ReviewQueue;
use App\Backoffice\Application\Port\SalesSummary;
use App\Backoffice\Application\Port\StockQueueCounts;
use App\Backoffice\Application\Port\StockQueues;
use App\Backoffice\Application\Query\CatalogSection;
use App\Backoffice\Application\Query\GetDashboard;
use App\Backoffice\Application\Query\GetDashboardHandler;
use App\Backoffice\Application\Query\QueueAccess;
use App\Backoffice\Application\Query\QueuesSection;
use App\Shared\Domain\BoundedCount;
use PHPUnit\Framework\TestCase;

final class GetDashboardHandlerTest extends TestCase
{
    public function testTheCatalogSectionIsTheEstimateAndTheNumberOfCategories(): void
    {
        $dashboard = $this->handler(new CatalogCounts(10, 3, null))(new GetDashboard(QueueAccess::none(), includeCatalog: true));

        self::assertEquals(new CatalogSection(10, 3), $dashboard->catalog);
    }

    public function testAMemberWithNoQueueAccessGetsNoQueueAndTheOwnersAreNeverAsked(): void
    {
        $orders = new RecordingOrderQueues(new OrderQueueCounts(new BoundedCount(1, false), new BoundedCount(2, false), new BoundedCount(3, false), new BoundedCount(4, false)));
        $stock = new RecordingStockQueues(new StockQueueCounts(new BoundedCount(5, false), new BoundedCount(6, false)));
        $catalog = new RecordingCatalogStatistics(new CatalogCounts(10, 3, new BoundedCount(7, false)));

        $refunds = new RecordingPaymentRefundQueue(new BoundedCount(8, false));

        $reviews = new RecordingReviewQueue(new BoundedCount(9, false));

        $dashboard = $this->handler($catalog, $orders, $stock, paymentRefunds: $refunds, reviews: $reviews)(new GetDashboard(QueueAccess::none(), includeCatalog: true));

        self::assertEquals(new QueuesSection(null, null, null, null, null, null, null, null, null, null), $dashboard->queues);
        self::assertSame([], $orders->asked);
        self::assertSame(0, $stock->calls);
        self::assertSame(0, $refunds->calls);
        self::assertSame(0, $reviews->calls);
        self::assertSame([false], $catalog->asked, 'the products without images are not counted');
    }

    public function testEveryQueueComesFromItsOwnerOnlyWithItsAccess(): void
    {
        $orders = new RecordingOrderQueues(new OrderQueueCounts(new BoundedCount(1, false), new BoundedCount(2, false), new BoundedCount(3, false), new BoundedCount(1000, true)));
        $stock = new RecordingStockQueues(new StockQueueCounts(new BoundedCount(5, false), new BoundedCount(6, false)));
        $catalog = new RecordingCatalogStatistics(new CatalogCounts(10, 3, new BoundedCount(7, false)));

        $dashboard = $this->handler($catalog, $orders, $stock, paymentRefunds: new RecordingPaymentRefundQueue(new BoundedCount(1000, true)), reviews: new RecordingReviewQueue(new BoundedCount(9, false)), ksefRejections: new RecordingKsefRejectionQueue(new BoundedCount(11, false)))(
            new GetDashboard(new QueueAccess(viewOrders: true, viewPendingPayments: true, completeRefunds: true, manageStock: true, manageProducts: true, managePaymentRefunds: true, moderateReviews: true, manageInvoices: true), includeCatalog: true),
        );

        self::assertEquals(new QueuesSection(
            new BoundedCount(1, false),
            new BoundedCount(2, false),
            new BoundedCount(3, false),
            new BoundedCount(1000, true),
            new BoundedCount(5, false),
            new BoundedCount(6, false),
            new BoundedCount(7, false),
            new BoundedCount(1000, true),
            new BoundedCount(9, false),
            new BoundedCount(11, false),
        ), $dashboard->queues);
        self::assertSame([[true, true, true]], $orders->asked);
        self::assertSame([true], $catalog->asked);
    }

    /**
     * @return iterable<string, array{QueueAccess, array{bool, bool, bool}, QueuesSection}> the access of a role, what is asked of Ordering and the queues it gets
     */
    public static function rolesOfTheStaff(): iterable
    {
        $paid = new BoundedCount(1, false);
        $new = new BoundedCount(2, false);
        $pending = new BoundedCount(3, false);
        $overdue = new BoundedCount(4, false);
        $out = new BoundedCount(5, false);
        $low = new BoundedCount(6, false);
        $images = new BoundedCount(7, false);
        $paymentRefunds = new BoundedCount(8, false);
        $reviews = new BoundedCount(9, false);
        $rejected = new BoundedCount(11, false);
        $requests = new BoundedCount(12, false);
        $lateComplaints = new BoundedCount(13, false);

        yield 'support' => [new QueueAccess(true, true, true, false, false, true, false, true, true), [true, true, true], new QueuesSection($paid, $new, $pending, $overdue, null, null, null, $paymentRefunds, null, $rejected, $requests, $lateComplaints)];
        yield 'warehouse' => [new QueueAccess(true, false, false, true, false, false, false, false, true), [true, false, false], new QueuesSection($paid, null, null, null, $out, $low, null, null, null, null, $requests, $lateComplaints)];
        yield 'requests only' => [new QueueAccess(false, false, false, false, false, false, false, false, true), [false, false, false], new QueuesSection(null, null, null, null, null, null, null, null, null, null, $requests, $lateComplaints)];
        yield 'marketing' => [new QueueAccess(false, false, false, false, true, false, true, false), [false, false, false], new QueuesSection(null, null, null, null, null, null, $images, null, $reviews, null)];
        yield 'refunds only' => [new QueueAccess(false, false, true, false, false, false, false, false), [false, false, true], new QueuesSection(null, null, $pending, $overdue, null, null, null, null, null, null)];
        yield 'payment refunds only' => [new QueueAccess(false, false, false, false, false, true, false, false), [false, false, false], new QueuesSection(null, null, null, null, null, null, null, $paymentRefunds, null, null)];
    }

    /**
     * @param array{bool, bool, bool} $askedOfOrders
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rolesOfTheStaff')]
    public function testOnlyTheQueuesOfTheAccessAreAskedForAndShown(QueueAccess $access, array $askedOfOrders, QueuesSection $expected): void
    {
        $orders = new RecordingOrderQueues(new OrderQueueCounts(new BoundedCount(1, false), new BoundedCount(2, false), new BoundedCount(3, false), new BoundedCount(4, false), new BoundedCount(12, false), new BoundedCount(13, false)));
        $stock = new RecordingStockQueues(new StockQueueCounts(new BoundedCount(5, false), new BoundedCount(6, false)));
        $catalog = new RecordingCatalogStatistics(new CatalogCounts(10, 3, new BoundedCount(7, false)));

        $refunds = new RecordingPaymentRefundQueue(new BoundedCount(8, false));
        $reviews = new RecordingReviewQueue(new BoundedCount(9, false));
        $rejections = new RecordingKsefRejectionQueue(new BoundedCount(11, false));

        $dashboard = $this->handler($catalog, $orders, $stock, paymentRefunds: $refunds, reviews: $reviews, ksefRejections: $rejections)(new GetDashboard($access, includeCatalog: true));

        self::assertEquals($expected, $dashboard->queues);
        self::assertSame([] === array_filter($askedOfOrders) && !$access->viewReturnRequests ? [] : [$askedOfOrders], $orders->asked);
        self::assertSame([] === $orders->asked ? [] : [$access->viewReturnRequests], $orders->askedReturnRequests);
        self::assertSame($access->managePaymentRefunds ? 1 : 0, $refunds->calls);
        self::assertSame($access->moderateReviews ? 1 : 0, $reviews->calls);
        self::assertSame($access->manageInvoices ? 1 : 0, $rejections->calls);
    }

    public function testTheSalesAreNotAskedForWithoutAccessAndAreNull(): void
    {
        $sales = new RecordingSalesSummary();

        $dashboard = $this->handler(new CatalogCounts(1, 1, null), sales: $sales)(new GetDashboard(QueueAccess::none()));

        self::assertNull($dashboard->sales);
        self::assertSame(0, $sales->calls);
    }

    public function testTheSalesComeFromTheirOwnerWithAccess(): void
    {
        $sales = new RecordingSalesSummary();

        $dashboard = $this->handler(new CatalogCounts(1, 1, null), sales: $sales)(new GetDashboard(QueueAccess::none(), includeSales: true));

        self::assertSame($sales->summary(), $dashboard->sales);
        self::assertSame(2, $sales->calls, 'once by the dashboard, once by the check of the test');
    }

    private function handler(CatalogCounts|CatalogStatistics $statistics, ?OrderQueues $orders = null, ?StockQueues $stock = null, ?SalesSummary $sales = null, ?PaymentRefundQueue $paymentRefunds = null, ?ReviewQueue $reviews = null, ?KsefRejectionQueue $ksefRejections = null): GetDashboardHandler
    {
        return new GetDashboardHandler(
            $statistics instanceof CatalogStatistics ? $statistics : new RecordingCatalogStatistics($statistics),
            $orders ?? new RecordingOrderQueues(new OrderQueueCounts(null, null, null, null)),
            $stock ?? new RecordingStockQueues(new StockQueueCounts(new BoundedCount(0, false), new BoundedCount(0, false))),
            $sales ?? new RecordingSalesSummary(),
            $paymentRefunds ?? new RecordingPaymentRefundQueue(),
            $reviews ?? new RecordingReviewQueue(),
            $ksefRejections ?? new RecordingKsefRejectionQueue(),
        );
    }
}
