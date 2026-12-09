<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * The stock of up to 1000 SKUs and the warehouses a CSV import of stock needs (docs/features/csv-transfer/spec.md, I8,
 * I10): read straight from the store, never cached.
 */
final readonly class GetImportStock
{
    /**
     * @param list<string> $skus as stored (CodeText)
     */
    public function __construct(public array $skus)
    {
    }
}
