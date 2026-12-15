<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

/**
 * A row of the list of the refunds of payments. $orderNumber is null only when Ordering no longer knows the order.
 */
final readonly class PaymentRefundView
{
    public function __construct(
        public string $paymentId,
        public string $orderId,
        public ?string $orderNumber,
        public string $provider,
        public int $amount,
        public string $currency,
        public \DateTimeImmutable $executedAt,
        public RefundView $refund,
        /** The buyer of the order; null only when the order is no longer known. */
        public ?string $buyerName = null,
        public ?string $buyerEmail = null,
    ) {
    }
}
