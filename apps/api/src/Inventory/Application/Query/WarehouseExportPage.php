<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * A page of the export of the warehouses: the warehouses, the cursor after them (the cursor it was read after when it is
 * empty) and whether the warehouses ended.
 */
final readonly class WarehouseExportPage
{
    /**
     * @param list<WarehouseSummary> $items
     * @param array<string, mixed>   $cursor
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
