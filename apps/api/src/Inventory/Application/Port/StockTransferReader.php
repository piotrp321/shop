<?php

declare(strict_types=1);

namespace App\Inventory\Application\Port;

use App\Inventory\Application\Query\StockTransferDetail;
use App\Inventory\Application\Query\StockTransferSummary;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * Reads the stock transfers for the panel, without a lock.
 */
interface StockTransferReader
{
    /**
     * Transfers by number descending, strictly below $after.
     *
     * @return list<array{0: int, 1: StockTransferSummary}> at most $limit, with the number of each
     */
    public function page(?string $status, ?string $warehouseId, ?int $after, int $limit): array;

    /**
     * @param string $id a UUID
     */
    public function detail(string $id): ?StockTransferDetail;

    /**
     * The units of the variants on their way in dispatched transfers (in_transit), by the transfer lines of the variants;
     * with $destinationWarehouseId only those on their way to that warehouse.
     *
     * @param list<VariantId> $variantIds
     *
     * @return array<string, int> by variant id; a variant with nothing on the way is absent
     */
    public function inTransitOf(array $variantIds, ?WarehouseId $destinationWarehouseId): array;
}
