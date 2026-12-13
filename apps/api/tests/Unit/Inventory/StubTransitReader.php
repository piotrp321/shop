<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory;

use App\Inventory\Application\Port\StockTransferReader;
use App\Inventory\Application\Query\StockTransferDetail;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * The units of variants in transit by destination warehouse, set by a test; no transfer is listed.
 */
final class StubTransitReader implements StockTransferReader
{
    /** @var array<string, array<string, int>> variant id => destination warehouse id => units in transit */
    public array $inTransit = [];

    public function page(?string $status, ?string $warehouseId, ?int $after, int $limit): array
    {
        return [];
    }

    public function detail(string $id): ?StockTransferDetail
    {
        return null;
    }

    public function inTransitOf(array $variantIds, ?WarehouseId $destinationWarehouseId): array
    {
        $units = [];
        foreach ($variantIds as $variantId) {
            foreach ($this->inTransit[$variantId->toString()] ?? [] as $destination => $quantity) {
                if (null === $destinationWarehouseId || $destination === $destinationWarehouseId->toString()) {
                    $units[$variantId->toString()] = ($units[$variantId->toString()] ?? 0) + $quantity;
                }
            }
        }

        return $units;
    }
}
