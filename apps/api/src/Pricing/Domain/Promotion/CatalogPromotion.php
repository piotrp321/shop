<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

use App\Pricing\Domain\Combination\Combinations;

/**
 * A catalog promotion as a price reads it: what it takes off and with what it combines.
 */
final readonly class CatalogPromotion
{
    public function __construct(
        public PromotionId $id,
        public PromotionBenefit $benefit,
        public Combinations $combinations,
    ) {
    }
}
