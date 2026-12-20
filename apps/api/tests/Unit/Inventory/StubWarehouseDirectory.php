<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory;

use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Application\Query\WarehouseSummary;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * The warehouses and their rows of variants, set by a test.
 */
final class StubWarehouseDirectory implements WarehouseDirectory
{
    /** @var array<string, array<string, int>> variant id => warehouse id => physical */
    public array $units = [];
    /** @var list<string> */
    public array $warehouseIds = [];

    public function all(): array
    {
        return [];
    }

    public function idsOf(array $codes): array
    {
        return [];
    }

    public function page(?WarehouseId $after, int $limit): array
    {
        return [];
    }

    public function find(WarehouseId $id): ?WarehouseSummary
    {
        return \in_array($id->toString(), $this->warehouseIds, true) ? new WarehouseSummary($id->toString(), 'WH', 'Magazyn', 1, null, null, null, null, null, null, 1) : null;
    }

    public function stockOf(array $variantIds): array
    {
        return [];
    }

    public function unitsOf(array $variantIds, ?WarehouseId $warehouse = null): array
    {
        $wanted = array_map(static fn (VariantId $id): string => $id->toString(), $variantIds);
        $units = array_intersect_key($this->units, array_flip($wanted));

        return null === $warehouse ? $units : array_filter(array_map(static fn (array $byWarehouse): array => array_intersect_key($byWarehouse, [$warehouse->toString() => true]), $units));
    }
}
