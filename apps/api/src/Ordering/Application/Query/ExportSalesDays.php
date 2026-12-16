<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * A page of the export of the sales report: up to $limit days of the range from $from to $to (Y-m-d, checked by the
 * caller) after the day $after (null: from the first one).
 */
final readonly class ExportSalesDays
{
    /**
     * @param positive-int $limit
     */
    public function __construct(
        public string $from,
        public string $to,
        public ?string $after,
        public int $limit,
    ) {
    }
}
