<?php

declare(strict_types=1);

namespace App\Inventory\Application\Port;

use App\Inventory\Application\Query\VariantWarehouseStock;
use App\Inventory\Application\Query\WarehouseSummary;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * Reads of the warehouses for the panel and for other modules, without locks.
 */
interface WarehouseDirectory
{
    /**
     * @return list<WarehouseSummary> every warehouse by priority, then by code
     */
    public function all(): array;

    /**
     * @param positive-int $limit
     *
     * @return list<WarehouseSummary> at most $limit warehouses by id, those after $after (the first ones without it)
     */
    public function page(?WarehouseId $after, int $limit): array;

    public function find(WarehouseId $id): ?WarehouseSummary;

    /**
     * The warehouses with the given codes, in one read; an unknown code is absent.
     *
     * @param list<string> $codes in capitals
     *
     * @return array<string, string> warehouse id by code
     */
    public function idsOf(array $codes): array;

    /**
     * The warehouses of many variants in one read.
     *
     * @param list<VariantId> $variantIds
     *
     * @return array<string, list<VariantWarehouseStock>> by variant id, the warehouses the variant has a row in, by
     *                                                    priority, then by code; a variant without a row is absent
     */
    public function stockOf(array $variantIds): array;

    /**
     * The units of many variants in their warehouses in one read, for a batch of a CSV import or export.
     *
     * @param list<VariantId>  $variantIds
     * @param WarehouseId|null $warehouse  only the units in this warehouse; null for every warehouse
     *
     * @return array<string, array<string, int>> the physical units by warehouse id, by variant id; a variant without a row is absent
     */
    public function unitsOf(array $variantIds, ?WarehouseId $warehouse = null): array;
}
