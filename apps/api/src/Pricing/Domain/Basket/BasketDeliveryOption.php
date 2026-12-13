<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Basket;

/**
 * A delivery method the quote prices (R13): its price and its free delivery threshold (null: none). The cart passes
 * every method available for it (before a method is chosen the cheapest counts), the order the chosen one.
 */
final readonly class BasketDeliveryOption
{
    public function __construct(
        public string $methodId,
        public int $priceGross,
        public ?int $freeFromGross,
    ) {
    }
}
