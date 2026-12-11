<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * The copy of the pickup point the order goes to (docs/features/checkout-delivery/spec.md, D9), as the point was at
 * the placement, never a reference: its code, name, address and opening hours. An order has either a shipping
 * address or a pickup point.
 */
final readonly class OrderPickupPoint
{
    private function __construct(
        private string $code,
        private string $name,
        private string $street,
        private string $postalCode,
        private string $city,
        private string $openingHours,
    ) {
    }

    /**
     * @throws InvalidOrder a copy the columns cannot keep
     */
    public static function of(string $code, string $name, string $street, string $postalCode, string $city, string $openingHours): self
    {
        foreach ([[$code, 20], [$name, 100], [$street, 100], [$postalCode, 6], [$city, 60], [$openingHours, 100]] as [$value, $max]) {
            $length = mb_strlen($value);
            if (0 === $length || $length > $max) {
                throw new InvalidOrder('A copy of a pickup point has every field of 1 to its limit of characters.');
            }
        }

        return new self($code, $name, $street, $postalCode, $city, $openingHours);
    }

    public function code(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function street(): string
    {
        return $this->street;
    }

    public function postalCode(): string
    {
        return $this->postalCode;
    }

    public function city(): string
    {
        return $this->city;
    }

    public function openingHours(): string
    {
        return $this->openingHours;
    }
}
