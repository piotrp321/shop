<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * The cost of a delivery method for the quoted basket, after the free delivery promotion, and the total to pay with it:
 * with the method alone another combination may win than the one of the quote (R13); its cart discount, the code taken
 * off (null when the code is not used with the method) and its free delivery come with it.
 */
final readonly class QuotedDeliveryOption
{
    public function __construct(
        public string $methodId,
        public int $costGross,
        public ?int $missingToFreeGross,
        public int $totalGross,
        public ?QuotedCartPromotion $cartPromotion = null,
        public ?int $codeDiscountGross = null,
        public ?QuotedCartPromotion $freeDelivery = null,
    ) {
    }
}
