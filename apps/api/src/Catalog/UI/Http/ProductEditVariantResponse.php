<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ProductEditVariant;

final readonly class ProductEditVariantResponse
{
    /**
     * @param list<string> $values
     */
    public function __construct(
        public string $variantId,
        public array $values,
        public string $sku,
        public string $ean,
    ) {
    }

    public static function of(ProductEditVariant $variant): self
    {
        return new self($variant->variantId, $variant->values, $variant->sku, $variant->ean);
    }
}
