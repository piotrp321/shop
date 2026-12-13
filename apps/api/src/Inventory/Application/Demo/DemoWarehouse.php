<?php

declare(strict_types=1);

namespace App\Inventory\Application\Demo;

/**
 * A warehouse of the demo stock file besides the main one, as the file names it; DemoStockList checks it.
 */
final readonly class DemoWarehouse
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public int $priority,
        public ?string $street = null,
        public ?string $postalCode = null,
        public ?string $city = null,
        public ?string $contactPerson = null,
        public ?string $email = null,
        public ?string $phone = null,
    ) {
    }
}
