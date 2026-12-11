<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\OrderPickupPoint;

/**
 * The copy of the pickup point of an order (docs/features/checkout-delivery/spec.md, D9).
 */
final readonly class OrderPickupPointView
{
    public function __construct(
        public string $code,
        public string $name,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $openingHours,
    ) {
    }

    public static function of(OrderPickupPoint $point): self
    {
        return new self($point->code(), $point->name(), $point->street(), $point->postalCode(), $point->city(), $point->openingHours());
    }
}
