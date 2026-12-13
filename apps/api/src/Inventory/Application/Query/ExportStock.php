<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * A page of the export of stock (docs/features/csv-transfer/spec.md, "Gridy i kolumny"), with the stocks of the variants as
 * they are stored when the page is read. Answered with a {@see StockExportPage}.
 *
 * Without a level: the products of a snapshot of Catalog's index that match the name and the category, in the order of the
 * id (E5); the first page (null cursor) opens the snapshot, the caller releases it with the cursor of the last one.
 *
 * With a level (`out_of_stock`, `low_stock`; no name or category): the products with a variant at the level, read from the
 * stock records by product id with a keyset, the position in the cursor. The records have no moment of creation, so a
 * product that reaches the level during the export is in the file when its id is after the position; a product is read at
 * most once.
 *
 * With a warehouse (not with a level), as the list scoped to it: the same products, the rows of that warehouse only.
 */
final readonly class ExportStock
{
    /**
     * @param array<string, mixed>|null $cursor
     * @param positive-int              $limit  the most products of the page
     */
    public function __construct(
        public ?string $term,
        public ?string $categoryId,
        public ?string $level,
        public ?array $cursor,
        public int $limit,
        public ?string $warehouseId = null,
    ) {
    }
}
