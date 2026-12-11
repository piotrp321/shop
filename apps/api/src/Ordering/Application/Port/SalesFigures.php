<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * The sums of the sales read model for a period or a bucket of the report: the orders paid, their pieces and goods (net
 * and gross, in grosze) and the goods part of the refunds completed (docs/features/sales-reports/spec.md).
 */
final readonly class SalesFigures
{
    public function __construct(
        public int $orderCount = 0,
        public int $quantity = 0,
        public int $net = 0,
        public int $gross = 0,
        public int $refundNet = 0,
        public int $refundGross = 0,
    ) {
    }

    public function plus(self $other): self
    {
        return new self(
            $this->orderCount + $other->orderCount,
            $this->quantity + $other->quantity,
            $this->net + $other->net,
            $this->gross + $other->gross,
            $this->refundNet + $other->refundNet,
            $this->refundGross + $other->refundGross,
        );
    }
}
