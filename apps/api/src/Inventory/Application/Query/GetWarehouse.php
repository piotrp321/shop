<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * One warehouse, or null when there is none (also for an id that is not a UUID). Other modules ask it before they
 * name a warehouse in a command of Inventory (the restock of a returned order).
 */
final readonly class GetWarehouse
{
    public function __construct(public string $warehouseId)
    {
    }
}
