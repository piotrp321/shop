<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * The units a warehouse would give for a line of a reservation.
 */
final readonly class PickingPlanWarehouse
{
    public function __construct(
        public WarehouseRef $warehouse,
        public int $quantity,
    ) {
    }
}
