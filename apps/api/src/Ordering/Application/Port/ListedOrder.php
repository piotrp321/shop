<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * An order as the list of the panel reads it: amounts in grosze, the number of units of its lines, its refund as
 * stored (amount, due date and completion all null without one), its payment state (a value of PaymentState), the
 * name of its delivery method as copied at the placement (null for an order without one) and whether it goes to a
 * pickup point.
 */
final readonly class ListedOrder
{
    public function __construct(
        public string $orderId,
        public string $number,
        public \DateTimeImmutable $placedAt,
        public string $status,
        public string $email,
        public string $fullName,
        public int $totalGross,
        public string $currency,
        public int $itemCount,
        public ?int $pendingRefundAmount,
        public ?\DateTimeImmutable $pendingRefundDueAt,
        public string $paymentState,
        public ?string $deliveryMethodName,
        public bool $pickup,
    ) {
    }
}
