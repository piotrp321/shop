<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * What a batch of a CSV import of stock reads: the warehouses by code and the variants of its SKUs with their stock.
 */
final readonly class ImportStock
{
    /**
     * @param array<string, string>             $warehouses warehouse id by its code (in capitals)
     * @param array<string, ImportStockVariant> $variants   by SKU, only the SKUs of variants
     */
    public function __construct(
        public array $warehouses,
        public array $variants,
    ) {
    }
}
