<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\WarehouseSummary;

final readonly class WarehouseResponse
{
    public function __construct(
        public string $warehouseId,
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

    public static function of(WarehouseSummary $warehouse): self
    {
        return new self($warehouse->id, $warehouse->code, $warehouse->name, $warehouse->priority, $warehouse->street, $warehouse->postalCode, $warehouse->city, $warehouse->contactPerson, $warehouse->email, $warehouse->phone, $warehouse->version);
    }
}
