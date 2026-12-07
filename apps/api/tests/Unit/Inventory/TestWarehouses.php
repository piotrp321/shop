<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory;

use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * The warehouses of the unit tests of stock.
 */
final class TestWarehouses
{
    /** The main warehouse of the migration (docs/features/warehouses/spec.md, G1). */
    public const string MAIN = Warehouse::MAIN_ID;
    public const string SECOND = '0193a000-0000-7000-8000-000000000002';

    public static function main(): WarehouseId
    {
        return WarehouseId::fromString(self::MAIN);
    }

    public static function second(): WarehouseId
    {
        return WarehouseId::fromString(self::SECOND);
    }

    /**
     * @return list<WarehouseStock> all units in the main warehouse
     */
    public static function allInMain(int $physical): array
    {
        return 0 === $physical ? [] : [new WarehouseStock(self::main(), $physical)];
    }
}
