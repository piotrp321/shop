<?php

declare(strict_types=1);

namespace App\Inventory\Application\Port;

use App\Inventory\Domain\Stock\VariantId;

/**
 * The variants of SKUs as Catalog knows them, of drafts too (Catalog GetVariantIdsBySku).
 */
interface VariantsBySku
{
    public const int MAX_SKUS = 1000;

    /**
     * @param list<string> $skus 1 to 1000 SKUs as stored (CodeText)
     *
     * @return array<string, VariantId> by SKU, only the SKUs of variants
     */
    public function of(array $skus): array;
}
