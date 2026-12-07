<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

/**
 * One element of the picking plan of a shipment: the units of a variant taken from a warehouse (UUIDs, any letter case).
 */
final readonly class PickedUnits
{
    public function __construct(
        public string $variantId,
        public string $warehouseId,
        public int $quantity,
    ) {
    }
}
