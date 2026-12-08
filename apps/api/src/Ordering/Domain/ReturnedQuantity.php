<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * How many pieces of the line of a variant of an order a staff member received back (Order::registerReturn()) or puts
 * back on the stock (the ones fit for sale, Order::restockReturn()). Checked against the lines of the order there.
 */
final readonly class ReturnedQuantity
{
    public function __construct(
        public VariantId $variantId,
        public int $quantity,
    ) {
    }
}
