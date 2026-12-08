<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * Every warehouse (at most Warehouse::LIMIT) in the order shipments take units from: by priority, then by code.
 */
final readonly class ListWarehouses
{
}
