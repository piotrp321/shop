<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\SalesFigures;

/**
 * The metrics of one period of the sales report (docs/features/sales-reports/spec.md, D2), amounts in grosze: the
 * sales by the payments, the refunds by their completion and the sales after the refunds. The average is the gross per
 * order, rounded half away from zero (null without orders).
 */
final readonly class SalesReportTotals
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

    public static function of(SalesFigures $figures): self
    {
        return new self(
            $figures->orderCount,
            $figures->quantity,
            $figures->net,
            $figures->gross,
            0 === $figures->orderCount ? null : PeriodSales::rounded($figures->gross, $figures->orderCount),
            $figures->refundNet,
            $figures->refundGross,
            $figures->net - $figures->refundNet,
            $figures->gross - $figures->refundGross,
        );
    }
}
