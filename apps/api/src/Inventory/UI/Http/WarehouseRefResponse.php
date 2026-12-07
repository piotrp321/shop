<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\WarehouseRef;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The warehouse of a stock change.', required: ['warehouseId', 'code', 'name'])]
final readonly class WarehouseRefResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid', example: '0193a000-0000-7000-8000-000000000001')]
        public string $warehouseId,
        #[OA\Property(example: 'GLOWNY')]
        public string $code,
        #[OA\Property(example: 'Magazyn główny')]
        public string $name,
    ) {
    }

    public static function of(WarehouseRef $warehouse): self
    {
        return new self($warehouse->id, $warehouse->code, $warehouse->name);
    }
}
