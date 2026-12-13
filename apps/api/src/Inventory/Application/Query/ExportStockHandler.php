<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\CatalogSnapshots;
use App\Inventory\Application\Port\DescribedProduct;
use App\Inventory\Application\Port\ProductDirectory;
use App\Inventory\Application\Port\StockLevelProducts;
use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\ProductId;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportStockHandler
{
    /** The most products ProductDirectory::describe() takes at once (Catalog's ListProductVariants). */
    private const int DESCRIBED_AT_ONCE = 100;

    public function __construct(
        private CatalogSnapshots $snapshots,
        private ProductDirectory $products,
        private StockLevelProducts $levels,
        private StockListItems $items,
        private WarehouseDirectory $warehouses,
    ) {
    }

    /**
     * @throws InvalidStockList          when the level is unknown or comes with a name, a category or a warehouse
     * @throws WarehouseNotFound         when the warehouse does not exist
     * @throws \InvalidArgumentException when the cursor is not one of a page of this export
     */
    public function __invoke(ExportStock $query): StockExportPage
    {
        // A SKU is a row per warehouse: a page reads fewer products, so its rows stay near the limit.
        $warehouses = $this->warehouses->all();
        $only = null;
        if (null !== $query->warehouseId) {
            if (null !== $query->level) {
                throw InvalidStockList::levelWithWarehouse();
            }
            $only = WarehouseId::fromString($query->warehouseId);
            $warehouses = array_values(array_filter($warehouses, static fn (WarehouseSummary $warehouse): bool => $warehouse->id === $only->toString()));
            if ([] === $warehouses) {
                throw new WarehouseNotFound();
            }
        }
        $limit = max(1, intdiv($query->limit, max(1, \count($warehouses))));
        if (null === $query->level) {
            $page = $this->snapshots->read($query->term, $query->categoryId, $query->cursor, $limit);

            return $this->withWarehouses(new StockExportPage($this->items->of($page->products), $page->cursor, $page->ended), $warehouses, $only);
        }

        $level = AvailabilityLevel::tryFrom($query->level);
        if (null === $level || AvailabilityLevel::InStock === $level) {
            throw InvalidStockList::unknownLevel();
        }
        if (null !== $query->term || null !== $query->categoryId) {
            throw InvalidStockList::levelWithFilters();
        }
        $after = self::positionOf($query->cursor);
        $ids = $this->levels->page($level, $after, $limit);

        $described = [];
        foreach (array_chunk($ids, self::DESCRIBED_AT_ONCE) as $chunk) {
            $described = [...$described, ...$this->products->describe($chunk)];
        }
        // A product Catalog does not have (its records are not removed with it yet) is left out.
        $products = array_values(array_filter(array_map(static fn (ProductId $id): ?DescribedProduct => $described[$id->toString()] ?? null, $ids)));
        $last = [] === $ids ? $after : $ids[array_key_last($ids)];

        return $this->withWarehouses(new StockExportPage($this->items->of($products, $level), ['after' => $last?->toString()], \count($ids) < $limit), $warehouses, $only);
    }

    /**
     * The page with every warehouse and the units of its variants in them, so the file has a row per SKU and warehouse
     * in the format of the import (I8); the list itself shows the sums.
     *
     * @param list<WarehouseSummary> $warehouses
     * @param WarehouseId|null       $only       the warehouse of the filter: only its units are read
     */
    private function withWarehouses(StockExportPage $page, array $warehouses, ?WarehouseId $only): StockExportPage
    {
        $variants = [];
        foreach ($page->items as $product) {
            foreach ($product->variants as $variant) {
                $variants[] = VariantId::fromString($variant->variantId);
            }
        }

        return new StockExportPage(
            $page->items,
            $page->cursor,
            $page->ended,
            $warehouses,
            [] === $variants ? [] : $this->warehouses->unitsOf($variants, $only),
        );
    }

    /**
     * @param array<string, mixed>|null $cursor
     */
    private static function positionOf(?array $cursor): ?ProductId
    {
        if (null === $cursor) {
            return null;
        }
        $after = $cursor['after'] ?? null;
        if (!\array_key_exists('after', $cursor) || (null !== $after && !\is_string($after))) {
            throw new \InvalidArgumentException('The cursor is not one of a page of the export of stock by level.');
        }

        return null === $after ? null : ProductId::fromString($after);
    }
}
