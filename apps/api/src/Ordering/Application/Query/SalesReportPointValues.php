<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\SalesFigures;

/**
 * The values of the chart in one bucket of one period, amounts in grosze.
 */
final readonly class SalesReportPointValues
{
    public function __construct(
        public int $gross,
        public int $net,
        public int $orderCount,
        public int $quantity,
    ) {
    }

    public static function of(SalesFigures $figures): self
    {
        return new self($figures->gross, $figures->net, $figures->orderCount, $figures->quantity);
    }
}
