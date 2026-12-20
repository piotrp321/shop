<?php

declare(strict_types=1);

namespace App\Cart\Application\Port;

use App\Cart\Domain\VariantId;

/**
 * The one pricing of the purchasable lines of a cart (Pricing, decision D9): their effective unit prices, values and
 * totals, with the discount of a code or why the code gives none. The placement of an order prices them the same way.
 */
interface CartQuote
{
    /**
     * Without lines (only variants priced only) nothing is quoted: no code is looked at and the totals are 0.
     *
     * @param list<CartQuoteLine>      $lines        0 to 50 lines of distinct variants, in the order of the cart
     * @param string|null              $discountCode the code as the customer typed it (blank: no code), at most 64 characters
     * @param list<CartDeliveryOption> $methods      the delivery methods to price (the active ones)
     * @param list<VariantId>          $pricedOnly   the other lines of the cart, only for their current price; at least
     *                                               one line or one of them, at most 50 together
     */
    public function quote(array $lines, ?string $discountCode, array $methods = [], array $pricedOnly = []): CartQuoteResult;
}
