<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Port\CatalogCounts;
use App\Backoffice\Application\Port\CatalogStatistics;
use App\Backoffice\Application\Port\KsefRejectionQueue;
use App\Backoffice\Application\Port\OrderQueueCounts;
use App\Backoffice\Application\Port\OrderQueues;
use App\Backoffice\Application\Port\PaymentRefundQueue;
use App\Backoffice\Application\Port\ReviewQueue;
use App\Backoffice\Application\Port\SalesFigures;
use App\Backoffice\Application\Port\SalesSummary;
use App\Backoffice\Application\Port\StockQueues;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetDashboardHandler
{
    public function __construct(
        private CatalogStatistics $catalog,
        private OrderQueues $orderQueues,
        private StockQueues $stockQueues,
        private SalesSummary $sales,
        private PaymentRefundQueue $paymentRefunds,
        private ReviewQueue $reviews,
        private KsefRejectionQueue $ksefRejections,
    ) {
    }

    public function __invoke(GetDashboard $query): Dashboard
    {
        $access = $query->queues;
        // Managing products implies viewing them (the closure of the catalog of permissions).
        $counts = $query->includeCatalog ? $this->catalog->counts($access->manageProducts) : null;

        return new Dashboard(null === $counts ? null : $this->catalogSection($counts), $this->queues($access, $counts), $this->sales($query));
    }

    /**
     * Asked from their owner only for a staff member who may see them.
     */
    private function sales(GetDashboard $query): ?SalesFigures
    {
        return $query->includeSales ? $this->sales->summary() : null;
    }

    private function catalogSection(CatalogCounts $counts): CatalogSection
    {
        return new CatalogSection($counts->productCount, $counts->categoryCount);
    }

    /**
     * Each owner is asked only for the queues the staff member may see (the voters of the owners decided that), and
     * not at all when there are none.
     */
    private function queues(QueueAccess $access, ?CatalogCounts $catalog): QueuesSection
    {
        $refunds = $access->completeRefunds;
        $orders = $access->viewOrders || $access->viewPendingPayments || $refunds || $access->viewReturnRequests
            ? $this->orderQueues->counts($access->viewOrders, $access->viewPendingPayments, $refunds, $access->viewReturnRequests)
            : new OrderQueueCounts(null, null, null, null);
        $stock = $access->manageStock ? $this->stockQueues->counts() : null;

        return new QueuesSection(
            $orders->paidToShip,
            $orders->awaitingPayment,
            $orders->pendingRefunds,
            $orders->overdueRefunds,
            $stock?->outOfStockVariants,
            $stock?->lowStockVariants,
            $access->manageProducts ? $catalog?->productsWithoutImages : null,
            $access->managePaymentRefunds ? $this->paymentRefunds->pending() : null,
            $access->moderateReviews ? $this->reviews->pending() : null,
            $access->manageInvoices ? $this->ksefRejections->rejected() : null,
            $orders->returnRequests,
            $orders->overdueComplaints,
        );
    }
}
