<?php

declare(strict_types=1);

namespace App\Inventory\Application\Port;

use App\Inventory\Application\Query\StockTransferDetail;
use App\Inventory\Application\Query\StockTransferSummary;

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
}
