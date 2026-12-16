<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * How a method delivers (docs/features/checkout-delivery/spec.md, D5): a courier to the address of the order or to a
 * pickup point the customer chooses (D8).
 */
enum DeliveryKind: string
{
    case Courier = 'courier';
    case PickupPoint = 'pickup_point';

    /**
     * @throws InvalidDeliveryMethod
     */
    public static function of(string $value): self
    {
        return self::tryFrom($value) ?? throw InvalidDeliveryMethod::kind();
    }
}
