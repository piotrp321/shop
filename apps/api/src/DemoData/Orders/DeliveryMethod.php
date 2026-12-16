<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

/**
 * A delivery method of fixtures/delivery-methods.yaml as a generated order copies it: its id, name, tracking template and
 * price, the threshold from which it is free and whether it goes to a pickup point.
 */
final readonly class DeliveryMethod
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $trackingUrlTemplate,
        public int $priceGross,
        public ?int $freeFromGross,
        public bool $toPickupPoint,
        public int $weight,
    ) {
    }

    /**
     * The cost of the method for goods worth $subtotal gross before the discount of a code (Pricing: the threshold is
     * compared with the goods after the catalog promotions, R12; the generated orders take no free delivery promotion).
     */
    public function costFor(int $subtotal): int
    {
        return null !== $this->freeFromGross && $subtotal >= $this->freeFromGross ? 0 : $this->priceGross;
    }
}
