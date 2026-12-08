<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * The stock of a variant as stored after a command: physical, reserved, available (physical − reserved), the
 * availability level (out_of_stock, low_stock, in_stock), the version to base a correction on, the time of the
 * last change and, after a receipt or a correction, the physical units of its warehouse. A stored stock always has its version (an empty one is at version 0) and time; a variant without a
 * stored stock (see unstored()) has zeros, no version and no time.
 */
final readonly class StockView
{
    public function __construct(
        public string $variantId,
        public int $physical,
        public int $reserved,
        public int $available,
        public string $level,
        public ?int $version,
        public ?\DateTimeImmutable $updatedAt,
        public ?WarehouseStock $warehouse = null,
    ) {
    }

    public static function of(StockItem $item, ?WarehouseId $warehouse = null): self
    {
        return self::from($item, $item->version(), $item->updatedAt(), $warehouse);
    }

    /**
     * The view of a variant that has no stock record: the version and the time are null, not those of the placeholder.
     */
    public static function unstored(StockItem $item, ?WarehouseId $warehouse = null): self
    {
        return self::from($item, null, null, $warehouse);
    }

    private static function from(StockItem $item, ?int $version, ?\DateTimeImmutable $updatedAt, ?WarehouseId $warehouse): self
    {
        return new self(
            $item->id()->toString(),
            $item->physical(),
            $item->reserved(),
            $item->available(),
            AvailabilityLevel::of($item->available())->value,
            $version,
            $updatedAt,
            null === $warehouse ? null : new WarehouseStock($warehouse, $item->physicalIn($warehouse)),
        );
    }
}
