<?php

declare(strict_types=1);

namespace App\Catalog\Application\ProductPage;

/**
 * The offer of one variant on the page of a product: current and catalog gross price (in grosze, null without a
 * current price), the level, whether one unit can be bought and the promotion that gives the price (null outside one).
 */
final readonly class ProductPageVariantOffer
{
    public function __construct(
        public string $variantId,
        public string $label,
        public ?int $gross,
        public ?int $regularGross,
        public ?ProductPagePromotion $promotion,
        public string $level,
        public bool $purchasable,
    ) {
    }
}
