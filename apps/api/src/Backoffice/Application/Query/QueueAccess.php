<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

/**
 * Which queues of the dashboard the staff member may see, each decided by the voter of the module that owns the queue
 * (the caller asks them). A queue without access is not counted and is null in the answer.
 */
final readonly class QueueAccess
{
    /**
     * @param bool $viewOrders           the paid orders to ship (VIEW_ORDERS)
     * @param bool $viewPendingPayments  the orders awaiting payment (VIEW_PENDING_PAYMENTS)
     * @param bool $completeRefunds      the pending and the overdue refunds (COMPLETE_REFUND)
     * @param bool $manageStock          the variants out of stock and with a low stock (MANAGE_STOCK)
     * @param bool $manageProducts       the products without images (MANAGE_PRODUCTS)
     * @param bool $managePaymentRefunds the refunds of payments to do (MANAGE_PAYMENT_REFUNDS)
     * @param bool $moderateReviews      the reviews waiting for moderation (MODERATE_REVIEWS)
     * @param bool $manageInvoices       the documents rejected in KSeF (MANAGE_INVOICES)
     * @param bool $viewReturnRequests   the return and complaint requests waiting for a decision (VIEW_RETURN_REQUESTS)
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
