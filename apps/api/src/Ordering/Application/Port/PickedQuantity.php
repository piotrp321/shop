<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * One element of the picking plan of a shipment, as the staff member saw it: the units of a variant taken from
 * a warehouse of Inventory (docs/features/warehouses/spec.md, R6). Ordering passes the plan on; Inventory checks it.
 */
final readonly class PickedQuantity
{
    public function __construct(
        public string $variantId,
        public string $warehouseId,
        public int $quantity,
    ) {
    }
}
