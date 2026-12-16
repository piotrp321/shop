<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The metrics of one day of the export of the sales report.
 */
final readonly class SalesDay
{
    public function __construct(public string $day, public SalesReportTotals $totals)
    {
    }
}
