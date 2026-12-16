<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * A delivery method for the quote: its price and its free delivery threshold (null: none), both in grosze.
 */
final readonly class QuoteDeliveryOption
{
    public function __construct(
        public string $methodId,
        public int $priceGross,
        public ?int $freeFromGross,
    ) {
    }
}
