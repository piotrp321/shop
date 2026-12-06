<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * The physical units of a variant in one warehouse.
 */
final readonly class VariantWarehouseStock
{
    public function __construct(
        public WarehouseRef $warehouse,
        public int $physical,
    ) {
    }
}
