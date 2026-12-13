<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * The cost of a delivery method for the quoted basket, after the free delivery promotion.
 */
final readonly class QuotedDeliveryOption
{
    public function __construct(
        public string $methodId,
        public int $costGross,
        public ?int $missingToFreeGross,
    ) {
    }
}
