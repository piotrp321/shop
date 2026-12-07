<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\WarehouseSummary;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A warehouse.', required: ['warehouseId', 'code', 'name', 'priority', 'version'])]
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
        #[OA\Property(description: 'Version, to send with a change.', example: 1)]
        public int $version,
    ) {
    }

    public static function of(WarehouseSummary $warehouse): self
    {
        return new self($warehouse->id, $warehouse->code, $warehouse->name, $warehouse->priority, $warehouse->version);
    }
}
