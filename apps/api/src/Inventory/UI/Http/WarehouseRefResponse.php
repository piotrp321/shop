<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\WarehouseRef;

final readonly class WarehouseRefResponse
{
    public function __construct(
        public string $warehouseId,
        public string $code,
        public string $name,
    ) {
    }

    public static function of(WarehouseRef $warehouse): self
    {
        return new self($warehouse->id, $warehouse->code, $warehouse->name);
    }
}
