<?php

declare(strict_types=1);

namespace App\Cart\Application\Port;

/**
 * An active delivery method: its price and free delivery threshold in grosze. The tracking template of the method is
 * not part of it: the cart never shows it.
 */
final readonly class CartDeliveryOption
{
    /**
     * @param string $description empty without a description
     * @param string $kind        `courier` or `pickup_point` (docs/features/checkout-delivery/spec.md, D5)
     */
    public function __construct(
        public string $methodId,
        public string $name,
        public string $description,
        public int $priceGross,
        public ?int $freeFromGross,
        public string $kind = 'courier',
    ) {
    }
}
