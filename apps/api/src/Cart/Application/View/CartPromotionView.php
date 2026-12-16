<?php

declare(strict_types=1);

namespace App\Cart\Application\View;

/**
 * A cart promotion the quote applied: `percent` or `amount` with its value and the discount in grosze, or
 * `free_delivery` (no value and no amount: the saving is the cost of the delivery).
 */
final readonly class CartPromotionView
{
    public function __construct(
        public string $name,
        public string $kind,
        public ?int $value,
        public ?int $amountGross,
    ) {
    }
}
