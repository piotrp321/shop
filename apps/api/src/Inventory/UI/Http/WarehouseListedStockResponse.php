<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\WarehouseListedStock;

final readonly class WarehouseListedStockResponse
{
    public function __construct(
        public int $physical,
        public string $level,
    ) {
    }

    public static function of(WarehouseListedStock $stock): self
    {
        return new self($stock->physical, $stock->level);
    }
}
