<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\CartPromotionCopy;

/**
 * The copy of a cart promotion of an order (R14): `percent` or `amount` with its value and the discount on the goods,
 * or `free_delivery` without them.
 */
final readonly class OrderCartPromotionView
{
    public function __construct(
        public string $name,
        public string $kind,
        public ?int $value,
        public ?int $amountGross,
    ) {
    }

    public static function of(?CartPromotionCopy $copy): ?self
    {
        return null === $copy ? null : new self($copy->name(), $copy->kind(), $copy->value(), $copy->amount()?->amount());
    }
}
