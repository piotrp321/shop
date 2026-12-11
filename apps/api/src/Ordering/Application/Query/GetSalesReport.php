<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The sales report of the days from $from to $to (Y-m-d, Europe/Warsaw, both included), checked by the caller
 * (SalesReportRange::ofDays()).
 */
final readonly class GetSalesReport
{
    public const int RANKING_SIZE = 10;

    public function __construct(public string $from, public string $to)
    {
    }
}
