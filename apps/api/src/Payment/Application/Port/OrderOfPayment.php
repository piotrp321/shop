<?php

declare(strict_types=1);

namespace App\Payment\Application\Port;

/**
 * The number of the order of a payment and its buyer, as Ordering has them.
 */
final readonly class OrderOfPayment
{
    public function __construct(
        public string $number,
        public string $buyerName,
        public string $buyerEmail,
    ) {
    }
}
