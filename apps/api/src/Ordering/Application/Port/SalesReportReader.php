<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Application\Query\SalesReportRange;

/**
 * Reads the sales read models for the report (docs/features/sales-reports/spec.md): never the orders themselves.
 */
interface SalesReportReader
{
    /**
     * The sums of the range by the buckets of its step (SalesReportRange::buckets()), by the index of the bucket; a
     * bucket without sales is missing.
     *
     * @return array<int, SalesFigures>
     */
    public function buckets(SalesReportRange $range): array;

    /**
     * The best $limit products and categories (by the current primary category of the product) of the days of the range.
     */
    public function ranking(SalesReportRange $range, int $limit): SalesRanking;
}
