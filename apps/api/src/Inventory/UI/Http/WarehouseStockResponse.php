<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Stock\WarehouseStock;

final readonly class WarehouseStockResponse
{
    public function __construct(
        public string $warehouseId,
        public int $physical,
    ) {
    }

    public static function of(WarehouseStock $stock): self
    {
        return new self($stock->warehouseId->toString(), $stock->physical);
    }
}
