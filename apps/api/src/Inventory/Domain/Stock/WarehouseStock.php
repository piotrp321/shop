<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Stock;

use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * The physical units of one variant in one warehouse; also a quantity taken from a warehouse (WarehouseAllocation).
 */
final readonly class WarehouseStock
{
    public function __construct(
        public WarehouseId $warehouseId,
        public int $physical,
    ) {
    }
}
