<?php

declare(strict_types=1);

namespace App\Cart\Application\Port;

use App\Cart\Application\View\CartPromotionView;

/**
 * A delivery method priced by the quote: its cost, the amount missing to its free delivery threshold and the total to
 * pay with it. With the method alone another combination of the cart promotions and the code may win than the one of
 * the cart view (R13): the cart discount, the code taken off (null when the code is not used with the method) and the
 * free delivery of that combination, what the placement of an order with the method computes.
 */
final readonly class QuotedCartDelivery
{
    public function __construct(
        public int $costGross,
        public ?int $missingToFreeGross,
        public int $totalGross,
        public ?CartPromotionView $cartPromotion = null,
        public ?int $codeDiscountGross = null,
        public ?CartPromotionView $freeDelivery = null,
    ) {
    }
}
