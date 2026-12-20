<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\VariantWarehouseStock;

final readonly class VariantWarehouseStockResponse
{
    public function __construct(
        public string $warehouseId,
        public string $code,
        public string $name,
        public int $physical,
    ) {
    }

    public static function of(VariantWarehouseStock $stock): self
    {
        return new self($stock->warehouse->id, $stock->warehouse->code, $stock->warehouse->name, $stock->physical);
    }
}
