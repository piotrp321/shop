<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * A page of the export of prices (docs/features/csv-transfer/spec.md, E5): the products of a snapshot of Catalog's index
 * that match the name and the category, in the order of the id, with the prices of their variants as they are stored when
 * the page is read. The first page (null cursor) opens the snapshot; the caller releases it with the cursor of the last
 * one. Answered with a {@see PriceExportPage}.
 */
final readonly class ExportPrices
{
    /**
     * @param array<string, mixed>|null $cursor
     * @param positive-int              $limit  the most products of the page
     */
    public function __construct(
        public ?string $term,
        public ?string $categoryId,
        public ?array $cursor,
        public int $limit,
    ) {
    }
}
