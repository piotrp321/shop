<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\WarehouseListedStock;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The stock of a variant in one warehouse: the physical units there. Reservations are of the variant, not of a warehouse, so there are neither reserved nor available units here.', required: ['physical', 'level'])]
final readonly class WarehouseListedStockResponse
{
    public function __construct(
        #[OA\Property(description: 'The units on the shelf of the warehouse.', minimum: 0, example: 7)]
        public int $physical,
        #[OA\Property(description: 'The level of the physical units: `out_of_stock` (none), `low_stock` (1 to 5) or `in_stock`; not the availability for sale.', enum: ['out_of_stock', 'low_stock', 'in_stock'])]
        public string $level,
    ) {
    }

    public static function of(WarehouseListedStock $stock): self
    {
        return new self($stock->physical, $stock->level);
    }
}
