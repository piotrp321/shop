<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

final readonly class StockTransferPage
{
    /**
     * @param list<StockTransferSummary> $items newest first
     * @param string|null                $next  the `after` of the next page, null on the last page
     */
    public function __construct(
        public array $items,
        public ?string $next,
    ) {
    }
}
