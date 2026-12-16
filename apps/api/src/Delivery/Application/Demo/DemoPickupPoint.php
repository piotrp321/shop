<?php

declare(strict_types=1);

namespace App\Delivery\Application\Demo;

final readonly class DemoPickupPoint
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
