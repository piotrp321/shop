<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\PickingPlanWarehouse;

final readonly class PickingPlanWarehouseResponse
{
    public function __construct(
        public string $warehouseId,
        public string $code,
        public string $name,
        public int $quantity,
    ) {
    }

    public static function of(PickingPlanWarehouse $part): self
    {
        return new self($part->warehouse->id, $part->warehouse->code, $part->warehouse->name, $part->quantity);
    }
}
