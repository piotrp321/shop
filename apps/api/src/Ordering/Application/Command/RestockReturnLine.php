<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

/**
 * The pieces of one variant of the order put back on the stock.
 */
final readonly class RestockReturnLine
{
    /**
     * @param string $variantId a UUID
     */
    public function __construct(
        public string $variantId,
        public int $quantity,
    ) {
    }
}
