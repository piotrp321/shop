<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * A line of an order: the unit gross after the promotion, the discount of the code on the line and the gross of the
 * line after it (unitGross × quantity − discount = gross).
 */
final readonly class OrderForInvoiceLine
{
    public function __construct(
        public string $productName,
        public string $variantLabel,
        public int $quantity,
        public int $unitGross,
        public int $vatRateBp,
        public int $discount,
        public int $gross,
        public int $returnedQuantity,
        public int $returnedGross,
    ) {
    }
}
