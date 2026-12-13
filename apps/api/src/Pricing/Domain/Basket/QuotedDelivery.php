<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Basket;

/**
 * The cost of a delivery method for the quoted basket: 0 from its threshold (compared with the goods before the cart
 * discount and the code, R12) or with a free delivery promotion for a method with a threshold (R11).
 *
 * @param int|null $missingToFreeGross what the goods lack to the threshold; null when the cost is 0 or there is no threshold
 *
 * With the method alone a combination of the cart promotions and the code may win other than the one of the quote
 * before the choice (R13): the total to pay, the cart discount, the code taken off and the free delivery are those of
 * that combination, what the placement of an order with the method computes
 */
final readonly class QuotedDelivery
{
    public function __construct(
        public string $methodId,
        public int $costGross,
        public ?int $missingToFreeGross,
        public int $totalGross,
        public ?AppliedCartPromotion $cartDiscount = null,
        public ?int $codeAmountGross = null,
        public ?CartPromotion $freeDelivery = null,
    ) {
    }
}
