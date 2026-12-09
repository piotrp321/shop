<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * The catalog prices of up to 1000 SKUs as a CSV import of prices needs them (docs/features/csv-transfer/spec.md, I7,
 * I10): read straight from the store, never cached.
 */
final readonly class GetImportPrices
{
    /**
     * @param list<string> $skus as stored (CodeText)
     */
    public function __construct(public array $skus)
    {
    }
}
