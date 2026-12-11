<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The i-th bucket of the chart in both periods. The periods have as many days but, by hours across a change of the clock
 * or by calendar months, may have one bucket more or less: the series is as long as the longer period, and the start and
 * the values of the other one are null where it has no such bucket.
 */
final readonly class SalesReportPoint
{
    public function __construct(
        public ?\DateTimeImmutable $start,
        public ?\DateTimeImmutable $previousStart,
        public ?SalesReportPointValues $current,
        public ?SalesReportPointValues $previous,
    ) {
    }
}
