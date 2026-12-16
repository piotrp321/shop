<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * The cart promotion a quote applied: `benefitKind` `percent` or `amount` with its value, or `free_delivery` (then
 * `benefitValue` and `amountGross` are null; the saving is in the cost of the delivery).
 */
final readonly class QuotedCartPromotion
{
    public function __construct(
        public string $promotionId,
        public string $name,
        public string $benefitKind,
        public ?int $benefitValue,
        public ?int $amountGross,
    ) {
    }
}
