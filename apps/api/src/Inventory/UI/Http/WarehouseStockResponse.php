<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Stock\WarehouseStock;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The physical units of a product variant in one warehouse.', required: ['warehouseId', 'physical'])]
final readonly class WarehouseStockResponse
{
    public function __construct(
        #[OA\Property(description: 'Warehouse id (UUID).', format: 'uuid')]
        public string $warehouseId,
        #[OA\Property(description: 'Units on the shelves of the warehouse.', example: 7)]
        public int $physical,
    ) {
    }

    public static function of(WarehouseStock $stock): self
    {
        return new self($stock->warehouseId->toString(), $stock->physical);
    }
}
