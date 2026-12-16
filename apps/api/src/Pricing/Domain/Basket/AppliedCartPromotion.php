<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Basket;

use App\Pricing\Domain\Money\Money;

/**
 * The cart promotion a quote applied and the discount it gave (at least one grosz).
 */
final readonly class AppliedCartPromotion
{
    public function __construct(
        public CartPromotion $promotion,
        public Money $amount,
    ) {
    }
}
