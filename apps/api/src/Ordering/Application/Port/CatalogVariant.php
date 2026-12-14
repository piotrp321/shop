<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Domain\ProductId;

/**
 * What an order line copies of a variant from Catalog: its product, the product name, the variant label (empty
 * for the default variant) and the SKU (null when it has none); the image is not copied, the panel shows it as it is now.
 */
final readonly class CatalogVariant
{
    public function __construct(
        public ProductId $productId,
        public string $productName,
        public string $variantLabel,
        public ?string $sku = null,
        public ?CatalogImage $image = null,
    ) {
    }
}
