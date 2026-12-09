<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Domain\Stock\CorrectionBelowReserved;
use App\Inventory\Domain\Stock\CorrectionReason;
use App\Inventory\Domain\Stock\InvalidStockQuantity;
use App\Inventory\Domain\Stock\PhysicalStockLimitExceeded;
use App\Inventory\Domain\Stock\StockChangeOrigin;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockNote;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * A variant of a SKU with the stock a correction is based on: the version (null without a stored stock), the physical
 * and reserved units and the units of each warehouse the variant has a row in.
 */
final readonly class ImportStockVariant
{
    /**
     * @param array<string, int> $warehouses the physical units by warehouse id
     */
    public function __construct(
        public string $variantId,
        public ?int $version,
        public int $physical,
        public int $reserved,
        public array $warehouses,
    ) {
    }

    /**
     * Whether counting the units in the warehouse changes the stock, decided by the rules of the stock itself on a copy
     * of it (nothing is stored).
     *
     * @return bool false when the warehouse already holds the units
     *
     * @throws InvalidStockQuantity
     * @throws CorrectionBelowReserved
     * @throws PhysicalStockLimitExceeded
     */
    public function changedBy(string $warehouseId, int $counted): bool
    {
        $item = StockItem::reconstitute(
            VariantId::fromString($this->variantId),
            $this->physical,
            $this->reserved,
            $this->version ?? 0,
            new \DateTimeImmutable(),
            array_map(
                static fn (string $id, int $units): WarehouseStock => new WarehouseStock(WarehouseId::fromString($id), $units),
                array_keys($this->warehouses),
                $this->warehouses,
            ),
        );

        return $item->correct(WarehouseId::fromString($warehouseId), $counted, CorrectionReason::fromString('inventory_count'), StockNote::none(), StockChangeOrigin::system());
    }
}
