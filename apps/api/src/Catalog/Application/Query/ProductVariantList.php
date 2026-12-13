<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

final readonly class ProductVariantList
{
    /**
     * @param list<string>        $variantAxes names of the axes, none for a product with the default variant
     * @param list<VariantOption> $variants    in presentation order
     * @param string              $taxClass    the code of the tax class of the product
     * @param string              $productName the name of the product
     * @param ImageView|null      $image       the first image of the product in the `thumbnail` size; null when it has none or
     *                                         the query did not ask for images
     */
    public function __construct(
        public string $productId,
        public array $variantAxes,
        public array $variants,
        public string $taxClass,
        public string $productName,
        public ?ImageView $image = null,
    ) {
    }
}
