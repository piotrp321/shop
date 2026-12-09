<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

final readonly class StockExportPage
{
    /**
     * @param list<StockListItem>               $items
     * @param array<string, mixed>              $cursor     JSON-safe; also on the last page, which holds the snapshot until it is released
     * @param list<WarehouseSummary>            $warehouses every warehouse, by priority, then by code
     * @param array<string, array<string, int>> $units      the physical units by warehouse id, by variant id; a variant or a
     *                                                      warehouse without a row has none
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
        public array $warehouses = [],
        public array $units = [],
    ) {
    }
}
