<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

/**
 * A pickup point as the checkout shows it and the order copies it (D6, D9).
 */
final readonly class PickupPointView
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $openingHours,
    ) {
    }
}
