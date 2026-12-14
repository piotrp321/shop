<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\Order;
use App\Ordering\Domain\StaffTransition;

/**
 * What a change of the status by staff does besides the status, for the window that confirms it (ORDERS-ADMIN, Z2):
 * the refund the cancellation opens (Order::cancellationRefund(), the very rule of Order::cancel()), whether the
 * customer gets an email (shipped, cancelled and every return, unless the contact is anonymized: NotificationSender),
 * whether the reservations go back on the stock (the cancellation, ChangeOrderStatusHandler) and whether an invoice is
 * issued (the shipment, IssueInvoiceOnShipment) or corrected (a return, always of a shipped order: CorrectInvoiceOnReturn).
 * The refund of a return depends on its pieces: QuoteReturn counts it.
 */
final readonly class TransitionEffectsView
{
    /**
     * @param int|null $refundAmount in grosze, with $refundDueAt; null when the change opens no refund (or, for a return, until quoted)
     */
    public function __construct(
        public string $transition,
        public ?int $refundAmount,
        public ?string $refundCurrency,
        public ?\DateTimeImmutable $refundDueAt,
        public bool $customerNotified,
        public bool $stockReleased,
        public bool $invoiceIssued,
        public bool $invoiceCorrected,
    ) {
    }

    public static function of(Order $order, StaffTransition $transition, \DateTimeImmutable $now): self
    {
        $refund = StaffTransition::Cancel === $transition ? $order->cancellationRefund($now) : null;
        $notified = StaffTransition::Deliver !== $transition && !$order->contact()->isAnonymized();

        return new self(
            $transition->value,
            $refund?->amount()->amount(),
            $refund?->amount()->currency()->value,
            $refund?->dueAt(),
            $notified,
            StaffTransition::Cancel === $transition,
            StaffTransition::Ship === $transition,
            StaffTransition::Return === $transition,
        );
    }
}
