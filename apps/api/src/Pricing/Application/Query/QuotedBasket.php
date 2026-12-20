<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * The quote of a basket, amounts in grosze. The lines are those with an effective price, in the order of the basket;
 * the totals are their sums (`subtotalGross` before the code, `gross` after it). With a code, either `discount` (the
 * code applied) or `rejection` (why not); without one, both are null. `pricedOnly` has the effective unit gross of
 * the variants priced only that have an effective price.
 */
final readonly class QuotedBasket
{
    /**
     * @param list<QuotedBasketLine>     $lines
     * @param int                        $discountGross the cart discount plus the discount of the code
     * @param int                        $gross         the goods to pay, without the delivery
     * @param list<QuotedDeliveryOption> $deliveries    the delivery methods of the query, in its order
     * @param array<string, int>         $pricedOnly    the effective unit gross by variant id
     */
    public function __construct(
        public array $lines,
        public int $subtotalGross,
        public int $discountGross,
        public int $net,
        public int $vat,
        public int $gross,
        public string $currency,
        public ?QuotedDiscount $discount,
        public ?QuotedRejection $rejection,
        public ?QuotedCartPromotion $cartDiscount = null,
        public ?QuotedCartPromotion $freeDelivery = null,
        public array $deliveries = [],
        public array $pricedOnly = [],
    ) {
    }
}
