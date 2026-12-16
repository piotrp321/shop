<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\WarehouseSummary;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A warehouse.', required: ['warehouseId', 'code', 'name', 'priority', 'street', 'postalCode', 'city', 'contactPerson', 'email', 'phone', 'version'])]
final readonly class WarehouseResponse
{
    public function __construct(
        #[OA\Property(description: 'Warehouse id (UUID).', format: 'uuid')]
        public string $warehouseId,
        #[OA\Property(description: 'Code, upper-case, never changes.', example: 'GLOWNY')]
        public string $code,
        #[OA\Property(example: 'Magazyn główny')]
        public string $name,
        #[OA\Property(description: 'Shipments take units by ascending priority, then by code.', example: 1)]
        public int $priority,
        #[OA\Property(description: 'Street with the number, none when not given.', example: 'ul. Zakopiańska 62', nullable: true)]
        public ?string $street,
        #[OA\Property(description: 'Postal code, none when not given.', example: '30-418', nullable: true)]
        public ?string $postalCode,
        #[OA\Property(description: 'City, none when not given.', example: 'Kraków', nullable: true)]
        public ?string $city,
        #[OA\Property(description: 'Contact person, none when not given.', example: 'Marek Nowicki', nullable: true)]
        public ?string $contactPerson,
        #[OA\Property(description: 'E-mail address of the contact, none when not given.', example: 'krakow@sklep.example', nullable: true)]
        public ?string $email,
        #[OA\Property(description: 'Phone of the contact, none when not given.', example: '+48 12 555 01 02', nullable: true)]
        public ?string $phone,
        #[OA\Property(description: 'Version, to send with a change.', example: 1)]
        public int $version,
    ) {
    }

    public static function of(WarehouseSummary $warehouse): self
    {
        return new self($warehouse->id, $warehouse->code, $warehouse->name, $warehouse->priority, $warehouse->street, $warehouse->postalCode, $warehouse->city, $warehouse->contactPerson, $warehouse->email, $warehouse->phone, $warehouse->version);
    }
}
