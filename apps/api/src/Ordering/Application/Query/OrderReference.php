<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The number of an order and its buyer as the order has them (removed personal data stays as it was replaced).
 */
final readonly class OrderReference
{
    public function __construct(
        public string $number,
        public string $buyerName,
        public string $buyerEmail,
    ) {
    }
}
