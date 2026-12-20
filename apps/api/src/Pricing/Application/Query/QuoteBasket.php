<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * The one pricing of a basket, for the cart view and the placement of an order (decision D9): the effective prices of
 * its lines, read like GetCurrentPrices without the Omnibus price, the best allowed combination of an active cart
 * promotion, a free delivery and the code (R5) and the cost of the delivery methods given (R13).
 * A blank code is no code; a text that is no code is an unknown code (rejected as invalid), not an error.
 * The variants priced only (the lines of a cart that cannot be bought) get their effective unit gross from the same
 * read, outside the basket and its totals, so the cart view asks Pricing once.
 */
final readonly class QuoteBasket
{
    public const int MAX_LINES = 50;
    /** Longer than any code; the HTTP boundaries refuse a longer text first. */
    public const int MAX_CODE_LENGTH = 64;

    /**
     * @param list<QuoteBasketLine>     $lines           0 to 50 lines of distinct variants, in the order of the basket;
     *                                                   none only with variants priced only (nothing is quoted)
     * @param list<QuoteDeliveryOption> $deliveryOptions the methods available for the basket (the cart) or the chosen
     *                                                   one (an order); none: the delivery is not priced
     * @param list<string>              $pricedOnly      variant ids outside the lines, at most 50 with the lines, all
     *                                                   distinct
     */
    public function __construct(
        public array $lines,
        public ?string $discountCode = null,
        public array $deliveryOptions = [],
        public array $pricedOnly = [],
    ) {
    }
}
