<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

/**
 * A catalog promotion as the Omnibus price reads it: its period, what it takes off and, for a promotion of a
 * category, the category (null: it lists the variant).
 */
final readonly class PriorPromotion
{
    public function __construct(
        public PromotionPeriod $period,
        public CatalogPromotion $promotion,
        public ?string $categoryId = null,
    ) {
    }
}
