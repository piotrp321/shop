<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Application\View\OrderView;
use App\Ordering\Application\View\ReturnRequestView;

/**
 * The emails about a change of the status of an order, to its email address. Each returns once the mail transport
 * has accepted the mail; a failure of the transport is thrown, so the caller can retry.
 */
interface OrderStatusMailer
{
    /**
     * @throws \Throwable the mail transport refused or could not be reached
     */
    public function sendPaymentReceived(OrderView $order): void;

    /**
     * The cancellation for want of a payment.
     *
     * @throws \Throwable the mail transport refused or could not be reached
     */
    public function sendOrderCancelled(OrderView $order): void;

    /**
     * The cancellation of an order by staff; the refund is promised when it is due (the order was paid).
     *
     * @throws \Throwable the mail transport refused or could not be reached
     */
    public function sendOrderCancelledByStaff(OrderView $order, bool $refundDue): void;

    /**
     * @throws \Throwable the mail transport refused or could not be reached
     */
    public function sendOrderShipped(OrderView $order): void;

    /**
     * @param array<string, int> $quantities the pieces of the return by variant id
     *
     * @throws \Throwable the mail transport refused or could not be reached
     */
    public function sendReturnReceived(OrderView $order, array $quantities): void;

    /**
     * @throws \Throwable the mail transport refused or could not be reached
     */
    public function sendReturnRequestReceived(OrderView $order, ReturnRequestView $request): void;

    /**
     * @throws \Throwable the mail transport refused or could not be reached
     */
    public function sendReturnRequestRejected(OrderView $order, ReturnRequestView $request): void;

    /**
     * The link of a guest order to its corrected address (docs/features/order-edit/spec.md, E10).
     *
     * @throws \Throwable the mail transport refused or could not be reached
     */
    public function sendAccessLink(OrderView $order): void;
}
