<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\CategoryNotFound;
use App\Inventory\Application\Port\DescribedProduct;
use App\Inventory\Application\Port\DirectoryProduct;
use App\Inventory\Application\Port\InvalidStockListCursor;
use App\Inventory\Application\Port\ProductDirectory;
use App\Inventory\Application\Port\StockLevelProducts;
use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\ProductId;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseNotFound;
use App\Shared\Domain\BoundedCount;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListBackofficeStockHandler
{
    public function __construct(
        private ProductDirectory $products,
        private StockListItems $items,
        private StockLevelProducts $levels,
        private WarehouseDirectory $warehouses,
    ) {
    }

    /**
     * The page of products comes from Catalog (the search and the paging are its job), the variants of the whole page
     * from Catalog with one call and their stocks with one query. A variant without a stored stock is listed without
     * one; a stored stock, even an empty one at version 0, is listed as it is, so that a correction can be based on
     * its version. A product Catalog no longer has variants for (removed meanwhile) is listed without variants.
     *
     * With a level the page of products comes from the stock records instead (by product id, from the partial indexes
     * of the level), and Catalog only names the products and gives their variants; the variants at the level are marked.
     *
     * With a product id the page is that one product (a draft too) with all its variants, read by its id: the first
     * page, so with the bounded total of one, and an unknown product gives an empty page with a total of zero.
     *
     * @throws CategoryNotFound
     * @throws InvalidStockListCursor
     * @throws InvalidStockList
     * @throws WarehouseNotFound
     */
    public function __invoke(ListBackofficeStock $query): StockList
    {
        $warehouse = null;
        if (null !== $query->warehouseId) {
            if (null !== $query->level) {
                throw InvalidStockList::levelWithWarehouse();
            }
            $warehouse = WarehouseId::fromString($query->warehouseId);
            if (null === $this->warehouses->find($warehouse)) {
                throw new WarehouseNotFound();
            }
        }

        if (null !== $query->productId) {
            return $this->ofProduct($query, ProductId::fromString($query->productId), $warehouse);
        }

        if (null !== $query->level) {
            return $this->atLevel($query, self::levelOf($query));
        }

        $page = $this->products->page($query->term, $query->categoryId, $query->after, $query->perPage, $query->sort);
        if ([] === $page->items) {
            return new StockList([], $page->next, $page->total, $page->degraded);
        }

        $described = $this->products->describe(array_map(static fn (DirectoryProduct $product) => $product->id, $page->items), withImages: true);

        return new StockList(
            $this->items->of(array_map(static fn (DirectoryProduct $product): DescribedProduct => new DescribedProduct($product, $described[$product->id->toString()]->variants ?? [], $described[$product->id->toString()]->image ?? null), $page->items), null, $warehouse, true),
            $page->next,
            $page->total,
            $page->degraded,
        );
    }

    /**
     * @throws InvalidStockList
     */
    private function ofProduct(ListBackofficeStock $query, ProductId $productId, ?WarehouseId $warehouse): StockList
    {
        if (null !== $query->term || null !== $query->categoryId || null !== $query->after || null !== $query->sort || null !== $query->level) {
            throw InvalidStockList::productWithFilters();
        }

        $described = $this->products->describe([$productId], withImages: true)[$productId->toString()] ?? null;
        if (null === $described) {
            return new StockList([], null, new BoundedCount(0, false));
        }

        return new StockList($this->items->of([$described], null, $warehouse, true), null, new BoundedCount(1, false));
    }

    /**
     * One product more than the page is read: its presence tells there is a next page, and the cursor is the last product
     * of the page. The first page also carries the bounded total: the number of its rows when there is no next page
     * (nothing to count), otherwise the records are counted, never the table whole. A product Catalog does not have
     * (its records are not removed with it yet) is left out of the page.
     */
    private function atLevel(ListBackofficeStock $query, AvailabilityLevel $level): StockList
    {
        $after = null === $query->after ? null : StockLevelCursor::decode($query->after, $level)->productId;
        $ids = $this->levels->page($level, $after, $query->perPage + 1);
        $next = null;
        if (\count($ids) > $query->perPage) {
            $ids = \array_slice($ids, 0, $query->perPage);
            $next = StockLevelCursor::after($level, $ids[$query->perPage - 1])->encode();
            $total = null === $after ? $this->levels->count($level) : null;
        } else {
            $total = null === $after ? new BoundedCount(\count($ids), false) : null;
        }
        if ([] === $ids) {
            return new StockList([], $next, $total);
        }

        $described = $this->products->describe($ids, withImages: true);
        $products = [];
        foreach ($ids as $id) {
            if (isset($described[$id->toString()])) {
                $products[] = $described[$id->toString()];
            }
        }

        return new StockList($this->items->of($products, $level, null, true), $next, $total);
    }

    /**
     * @throws InvalidStockList
     */
    private static function levelOf(ListBackofficeStock $query): AvailabilityLevel
    {
        $level = null === $query->level ? null : AvailabilityLevel::tryFrom($query->level);
        if (null === $level || AvailabilityLevel::InStock === $level) {
            throw InvalidStockList::unknownLevel();
        }
        if (null !== $query->term || null !== $query->categoryId || null !== $query->sort) {
            throw InvalidStockList::levelWithFilters();
        }

        return $level;
    }
}
