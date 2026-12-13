<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Basket;

/**
 * The cost of a delivery method for the quoted basket: 0 from its threshold (compared with the goods before the cart
 * discount and the code, R12) or with a free delivery promotion for a method with a threshold (R11).
 *
 * @param int|null $missingToFreeGross what the goods lack to the threshold; null when the cost is 0 or there is no threshold
 */
final readonly class QuotedDelivery
{
    public function __construct(
        public string $methodId,
        public int $costGross,
        public ?int $missingToFreeGross,
    ) {
    }
}
