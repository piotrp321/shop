<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Basket;

use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;

/**
 * An active cart promotion as the quote reads it (R4): a percent or amount off the goods, or a free delivery, from a
 * minimum value of the goods.
 */
final readonly class CartPromotion
{
    public function __construct(
        public PromotionId $id,
        public string $name,
        public PromotionBenefit $benefit,
        public int $minimumGross,
        public Combinations $combinations,
    ) {
    }

    public function isFreeDelivery(): bool
    {
        return BenefitKind::FreeDelivery === $this->benefit->kind();
    }
}
