<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

/**
 * A payment of an order in the panel; $refund is null when the payment needs no refund.
 */
final readonly class OrderPaymentView
{
    public function __construct(
        public string $paymentId,
        public string $provider,
        public string $status,
        public int $amount,
        public string $currency,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $executedAt,
        public ?RefundView $refund,
    ) {
    }
}
