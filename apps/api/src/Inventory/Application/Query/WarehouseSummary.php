<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * A warehouse as the panel shows it, with the version to base a change on.
 */
final readonly class WarehouseSummary
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public int $priority,
        public ?string $street,
        public ?string $postalCode,
        public ?string $city,
        public ?string $contactPerson,
        public ?string $email,
        public ?string $phone,
        public int $version,
    ) {
    }
}
