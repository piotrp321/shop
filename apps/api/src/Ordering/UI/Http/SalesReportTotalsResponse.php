<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReportTotals;

final readonly class SalesReportTotalsResponse
{
    public function __construct(
        public int $orderCount,
        public int $quantity,
        public int $net,
        public int $gross,
        public ?int $averageOrderGross,
        public int $refundNet,
        public int $refundGross,
        public int $netAfterRefunds,
        public int $grossAfterRefunds,
    ) {
    }

    public static function of(SalesReportTotals $totals): self
    {
        return new self($totals->orderCount, $totals->quantity, $totals->net, $totals->gross, $totals->averageOrderGross, $totals->refundNet, $totals->refundGross, $totals->netAfterRefunds, $totals->grossAfterRefunds);
    }
}
