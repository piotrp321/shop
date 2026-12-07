<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * A line of a reservation and the units each warehouse would give for it.
 */
final readonly class PickingPlanLine
{
    /**
     * @param list<PickingPlanWarehouse> $warehouses in the order they are taken from
     */
    public function __construct(
        public string $variantId,
        public int $quantity,
        public array $warehouses,
    ) {
    }
}
