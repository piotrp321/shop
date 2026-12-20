<?php

declare(strict_types=1);

namespace App\Cart\Application\Port;

use App\Cart\Application\View\AppliedCartDiscount;
use App\Cart\Application\View\CartPromotionView;
use App\Cart\Application\View\RejectedCartDiscount;
use App\Cart\Domain\Money;

/**
 * The quote of the purchasable lines: a line without an effective price is not in `lines`. `gross` is the subtotal
 * less the discount; `discount` is null without a code.
 */
final readonly class CartQuoteResult
{
    /**
     * @param array<string, QuotedCartLine>     $lines         by variant id
     * @param Money                             $discountGross the cart discount plus the code
     * @param array<string, QuotedCartDelivery> $deliveries    by method id
     * @param array<string, Money>              $pricedOnly    the current gross of the variants priced only that have one
     */
    public function __construct(
        public array $lines,
        public Money $subtotalGross,
        public Money $discountGross,
        public Money $gross,
        public AppliedCartDiscount|RejectedCartDiscount|null $discount,
        public ?CartPromotionView $cartPromotion = null,
        public ?CartPromotionView $freeDelivery = null,
        public array $deliveries = [],
        public array $pricedOnly = [],
    ) {
    }
}
