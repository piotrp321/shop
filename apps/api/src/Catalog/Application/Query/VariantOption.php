<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

final readonly class VariantOption
{
    /**
     * @param string $sku the code of the seller, empty when there is none
     */
    public function __construct(
        public string $variantId,
        public string $label,
        public string $sku = '',
    ) {
    }
}
