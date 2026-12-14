<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * Where the money of an order stands, as Order::paymentState() derives it from the status, the payment and the
 * refunds of the order (the only place of the rule). The panel shows and filters it; the order stores it next to its
 * other columns so that the list filters it on an index, never as a second source of the state.
 */
enum PaymentState: string
{
    /** A refund of a cancellation or of a return is still to transfer (the pending refunds of the list). */
    case RefundPending = 'refund_pending';
    /** A new order waits for its payment. */
    case Awaiting = 'awaiting';
    /** Cancelled before anything was paid: by staff or past the deadline. */
    case Unpaid = 'unpaid';
    /** Paid, nothing refunded. */
    case Paid = 'paid';
    /** Paid, and some of the money went back with a return; the order is not returned or cancelled as a whole. */
    case PartiallyRefunded = 'partially_refunded';
    /** Paid, cancelled or returned as a whole, every refund transferred. */
    case Refunded = 'refunded';
}
