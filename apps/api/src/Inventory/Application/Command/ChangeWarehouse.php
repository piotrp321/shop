<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

/**
 * A staff member changes the name, the priority and the address and contact data of a warehouse they saw at expectedVersion. The code never changes.
 */
final readonly class ChangeWarehouse
{
    public function __construct(
        public string $id,
        public string $name,
        public int $priority,
        public ?string $street,
        public ?string $postalCode,
        public ?string $city,
        public ?string $contactPerson,
        public ?string $email,
        public ?string $phone,
        public int $expectedVersion,
    ) {
    }
}
