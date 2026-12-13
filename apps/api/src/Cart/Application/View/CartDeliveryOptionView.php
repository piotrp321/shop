<?php

declare(strict_types=1);

namespace App\Cart\Application\View;

/**
 * A delivery method of the cart. `totalGross` is the total to pay with this method: with the method alone another
 * combination of the cart promotions and the code may win than the one of the cart (R13), so the option carries its
 * cart discount, the code taken off (null when the code is not used with the method) and its free delivery. To show,
 * since the placement of an order checks the total again.
 */
final readonly class CartDeliveryOptionView
{
    public function __construct(
        public string $methodId,
        public string $name,
        public string $description,
        public int $costGross,
        public ?int $freeFromGross,
        public ?int $missingToFreeGross,
        public int $totalGross,
        public string $kind = 'courier',
        public ?CartPromotionView $cartPromotion = null,
        public ?int $codeDiscountGross = null,
        public ?CartPromotionView $freeDelivery = null,
    ) {
    }
}
