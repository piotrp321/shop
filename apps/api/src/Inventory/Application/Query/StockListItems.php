<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\DescribedProduct;
use App\Inventory\Application\Port\DirectoryVariant;
use App\Inventory\Application\Port\StockTransferReader;
use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockItemRepository;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * The products of Catalog with the stocks of all their variants, read with one query: the rows of the stock list and of its
 * export. A variant without a stored stock is listed without one; a stored stock, even an empty one at version 0, is
 * listed as it is, so that a correction can be based on its version. Each variant carries its units in transit; a list
 * scoped to a warehouse carries the physical units of the variants there, read with the warehouse rows of the page
 * variants by their key and picked here (an index on the warehouse alone would lead the planner to scan the warehouse).
 */
final readonly class StockListItems
{
    public function __construct(private StockItemRepository $stock, private WarehouseDirectory $warehouses, private StockTransferReader $transfers)
    {
    }

    /**
     * @param list<DescribedProduct> $products
     * @param AvailabilityLevel|null $level     the level of the list: its variants are marked
     * @param WarehouseId|null       $warehouse the warehouse the list is scoped to
     * @param bool                   $inTransit whether the units in transit are read (the export has no column for them)
     *
     * @return list<StockListItem>
     */
    public function of(array $products, ?AvailabilityLevel $level = null, ?WarehouseId $warehouse = null, bool $inTransit = false): array
    {
        $variantIds = [];
        foreach ($products as $described) {
            foreach ($described->variants as $variant) {
                $variantIds[] = $variant->id;
            }
        }

        if ([] === $variantIds) {
            return array_map(static fn (DescribedProduct $described): StockListItem => self::item($described, [], [], null, $level), $products);
        }
        $stored = [];
        foreach ($this->stock->findMany($variantIds) as $item) {
            $stored[$item->id()->toString()] = $item;
        }
        $inTransit = $inTransit ? $this->transfers->inTransitOf($variantIds, $warehouse) : [];
        $inWarehouse = null;
        if (null !== $warehouse) {
            $inWarehouse = [];
            foreach ($this->warehouses->unitsOf($variantIds) as $variantId => $units) {
                $inWarehouse[$variantId] = $units[$warehouse->toString()] ?? 0;
            }
        }

        return array_map(static fn (DescribedProduct $described): StockListItem => self::item($described, $stored, $inTransit, $inWarehouse, $level), $products);
    }

    /**
     * @param array<string, StockItem> $stored      variant id => stock
     * @param array<string, int>       $inTransit   variant id => units in transit
     * @param array<string, int>|null  $inWarehouse variant id => physical units in the warehouse of the list; null when
     *                                              the list is not scoped to one
     */
    private static function item(DescribedProduct $described, array $stored, array $inTransit, ?array $inWarehouse, ?AvailabilityLevel $level): StockListItem
    {
        return new StockListItem(
            $described->product->id->toString(),
            $described->product->name,
            array_map(
                static function (DirectoryVariant $variant) use ($stored, $inTransit, $inWarehouse, $level): StockListVariant {
                    $id = $variant->id->toString();
                    $item = $stored[$id] ?? null;
                    $listed = null === $item ? null : ListedStock::of($item);

                    return new StockListVariant(
                        $id,
                        $variant->label,
                        $listed,
                        null !== $level && $listed?->level === $level->value,
                        $variant->sku,
                        $inTransit[$id] ?? 0,
                        null === $inWarehouse ? null : WarehouseListedStock::of($inWarehouse[$id] ?? 0),
                    );
                },
                $described->variants,
            ),
            $described->image,
        );
    }
}
