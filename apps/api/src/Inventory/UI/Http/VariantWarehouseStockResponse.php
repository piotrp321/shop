<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\VariantWarehouseStock;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The physical units of a variant in a warehouse.', required: ['warehouseId', 'code', 'name', 'physical'])]
final readonly class VariantWarehouseStockResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid', example: '0193a000-0000-7000-8000-000000000001')]
        public string $warehouseId,
        #[OA\Property(example: 'GLOWNY')]
        public string $code,
        #[OA\Property(example: 'Magazyn główny')]
        public string $name,
        #[OA\Property(description: 'Units on the shelf of the warehouse.', minimum: 0, example: 12)]
        public int $physical,
    ) {
    }

    public static function of(VariantWarehouseStock $stock): self
    {
        return new self($stock->warehouse->id, $stock->warehouse->code, $stock->warehouse->name, $stock->physical);
    }
}
