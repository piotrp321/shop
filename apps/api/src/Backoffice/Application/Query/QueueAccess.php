<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

/**
 * Which queues of the dashboard the staff member may see, each under the permission of the work it leads to
 * (PermissionCatalog; the caller asks). A queue without access is not counted and is null in the answer.
 */
final readonly class QueueAccess
{
    /**
     * @param bool $viewOrders           the paid orders to ship (orders.view)
     * @param bool $viewPendingPayments  the orders awaiting payment (orders.pending_payments.view)
     * @param bool $completeRefunds      the pending and the overdue refunds (finance.refunds.manage)
     * @param bool $manageStock          the variants out of stock and with a low stock (inventory.stock.change)
     * @param bool $manageProducts       the products without images (catalog.products.manage)
     * @param bool $managePaymentRefunds the refunds of payments to do (finance.refunds.manage)
     * @param bool $moderateReviews      the reviews waiting for moderation (catalog.reviews.moderate)
     * @param bool $manageInvoices       the documents rejected in KSeF (finance.invoices.manage)
     * @param bool $viewReturnRequests   the return and complaint requests waiting for a decision (returns.view)
     */
    public function __construct(
        public bool $viewOrders,
        public bool $viewPendingPayments,
        public bool $completeRefunds,
        public bool $manageStock,
        public bool $manageProducts,
        public bool $managePaymentRefunds,
        public bool $moderateReviews,
        public bool $manageInvoices,
        public bool $viewReturnRequests = false,
    ) {
    }

    public static function none(): self
    {
        return new self(false, false, false, false, false, false, false, false);
    }
}
