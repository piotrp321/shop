<?php

declare(strict_types=1);

namespace App\Catalog\Application\ProductPage;

/**
 * The offer of the product for its page, as the offer module computes it (the answer of GET /api/v1/product-offers for
 * one product): the lowest gross price (in grosze) of the purchasable variants, whether their prices differ, the best
 * level among them and each variant. Catalog only carries it: what can be bought and the "from" price are decided by
 * the module that owns the offer.
 */
final readonly class ProductPageOffer
{
    /**
     * @param list<string>                  $variantAxes
     * @param list<ProductPageVariantOffer> $variants    in presentation order
     */
    public function __construct(
        public string $productId,
        public array $variantAxes,
        public ?int $fromGross,
        public ?ProductPageFromPromotion $fromPromotion,
        public bool $hasPriceRange,
        public string $currency,
        public string $level,
        public array $variants,
    ) {
    }
}
