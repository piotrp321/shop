<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * A page of the export of the warehouses (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): every warehouse, as the
 * list has no filters. Answered with a {@see WarehouseExportPage}.
 */
final readonly class ExportWarehouses
{
    /**
     * @param array<string, mixed>|null $cursor the cursor of the previous page, as it was returned
     * @param positive-int              $limit
     */
    public function __construct(
        public ?array $cursor,
        public int $limit,
    ) {
    }
}
