<?php

declare(strict_types=1);

namespace App\Inventory\Application\Port;

/**
 * A variant of Catalog with its SKU and the names a staff member knows it by.
 */
final readonly class DescribedVariant
{
    /**
     * @param string $sku   the code of the seller in Catalog, empty when there is none
     * @param string $label the values of the variant joined by ", ", empty for the default variant
     */
    public function __construct(
        public string $productId,
        public string $productName,
        public string $label,
        public string $sku,
    ) {
    }
}
