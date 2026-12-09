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
     * @return list<VariantWarehouseStock> the warehouses the variant has a row in, by priority, then by code
     */
    public function stockOf(VariantId $variantId): array;
}
