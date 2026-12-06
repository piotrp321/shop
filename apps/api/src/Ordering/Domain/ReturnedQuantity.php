<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * How many pieces of a variant of a returned order a staff member puts back on the stock (the ones fit for sale).
 * Checked against the lines of the order by Order::restockReturn().
 */
final readonly class ReturnedQuantity
{
    public function __construct(
        public VariantId $variantId,
        public int $quantity,
    ) {
    }
}
