<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\PickingPlanWarehouse;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The units of a line to take from a warehouse.', required: ['warehouseId', 'code', 'name', 'quantity'])]
final readonly class PickingPlanWarehouseResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid', example: '0193a000-0000-7000-8000-000000000001')]
        public string $warehouseId,
        #[OA\Property(example: 'GLOWNY')]
        public string $code,
        #[OA\Property(example: 'Magazyn główny')]
        public string $name,
        #[OA\Property(minimum: 1, example: 2)]
        public int $quantity,
    ) {
    }

    public static function of(PickingPlanWarehouse $part): self
    {
        return new self($part->warehouse->id, $part->warehouse->code, $part->warehouse->name, $part->quantity);
    }
}
