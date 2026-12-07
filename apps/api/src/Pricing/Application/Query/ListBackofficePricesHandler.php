<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\CategoryNotFound;
use App\Pricing\Application\Port\DescribedProduct;
use App\Pricing\Application\Port\DirectoryProduct;
use App\Pricing\Application\Port\InvalidPriceListCursor;
use App\Pricing\Application\Port\ProductDirectory;
use App\Pricing\Domain\Price\ProductId;
use App\Pricing\Domain\Tax\TaxClassWithoutRate;
use App\Shared\Domain\BoundedCount;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListBackofficePricesHandler
{
    public function __construct(
        private ProductDirectory $products,
        private PriceListItems $items,
    ) {
    }

    /**
     * The page of products comes from Catalog (the search and the paging are its job), the variants of the whole page
     * from Catalog with one call and their prices with one query. A variant without a price is listed without one;
     * a product Catalog no longer has variants for (removed meanwhile) is listed without variants.
     *
     * With a product id the page is that one product (a draft too) with all its variants, read by its id: the first
     * page, so with the bounded total of one, and an unknown product gives an empty page with a total of zero.
     *
     * @throws CategoryNotFound
     * @throws InvalidPriceListCursor
     * @throws InvalidPriceList
     * @throws TaxClassWithoutRate    when Catalog gives a class that has no rate (the contract test prevents it)
     */
    public function __invoke(ListBackofficePrices $query): PriceList
    {
        if (null !== $query->productId) {
            return $this->ofProduct($query, ProductId::fromString($query->productId));
        }

        $page = $this->products->page($query->term, $query->categoryId, $query->after, $query->perPage, $query->sort);
        if ([] === $page->items) {
            return new PriceList([], $page->next, $page->total, $page->degraded);
        }

        $variants = $this->products->variantsOf(array_map(static fn (DirectoryProduct $product) => $product->id, $page->items));
        // A product Catalog no longer has variants for (removed meanwhile) is listed without variants.
        $products = array_map(static fn (DirectoryProduct $product): DescribedProduct => new DescribedProduct($product, $variants[$product->id->toString()] ?? []), $page->items);

        return new PriceList($this->items->of($products), $page->next, $page->total, $page->degraded);
    }

    /**
     * @throws InvalidPriceList
     */
    private function ofProduct(ListBackofficePrices $query, ProductId $productId): PriceList
    {
        if (null !== $query->term || null !== $query->categoryId || null !== $query->after || null !== $query->sort) {
            throw InvalidPriceList::productWithFilters();
        }

        $described = $this->products->describe($productId);
        if (null === $described) {
            return new PriceList([], null, new BoundedCount(0, false));
        }

        return new PriceList($this->items->of([$described]), null, new BoundedCount(1, false));
    }
}
