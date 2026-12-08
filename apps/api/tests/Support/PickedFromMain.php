<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Inventory\Application\Command\PickedUnits;
use App\Inventory\Domain\Warehouse\Warehouse;

/**
 * The picking plan of a commit that takes every unit from the main warehouse (docs/features/warehouses/spec.md, R6):
 * the plan of a reservation whose stock waits there only.
 */
final class PickedFromMain
{
    /**
     * @param array<string, int> $units the units by variant id
     *
     * @return list<PickedUnits>
     */
    public static function units(array $units): array
    {
        $picking = [];
        foreach ($units as $variantId => $quantity) {
            $picking[] = new PickedUnits((string) $variantId, Warehouse::MAIN_ID, $quantity);
        }

        return $picking;
    }
}
