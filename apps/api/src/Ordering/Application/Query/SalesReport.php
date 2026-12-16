<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\SalesRanking;

/**
 * The sales report of a range of days compared with the days before it (docs/features/sales-reports/spec.md).
 */
final readonly class SalesReport
{
    /**
     * @param list<SalesReportPoint> $series
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $previousFrom,
        public string $previousTo,
        public SalesReportGranularity $granularity,
        public string $currency,
        public SalesReportTotals $current,
        public SalesReportTotals $previous,
        public SalesReportChange $change,
        public array $series,
        public SalesRanking $ranking,
    ) {
    }
}
