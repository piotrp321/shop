<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The refund of a return, in minor units of its currency.
 */
final readonly class ReturnQuote
{
    public function __construct(
        public int $amount,
        public string $currency,
    ) {
    }
}
