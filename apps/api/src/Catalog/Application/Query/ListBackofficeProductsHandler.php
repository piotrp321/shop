<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Address\ProductSlug;
use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Image\SizedImage;
use App\Catalog\Application\Port\BackofficeProductSource;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\ProductOfferFacts;
use App\Catalog\Application\Port\ProductRatingSource;
use App\Catalog\Domain\Category\CategoryNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListBackofficeProductsHandler
{
    public function __construct(
        private SearchBackofficeProductsHandler $search,
        private BackofficeProductSource $source,
        private ImageUrlGenerator $imageUrls,
        private ProductOfferFacts $offers,
        private ProductRatingSource $ratings,
    ) {
    }

    /**
     * The page comes from the search of the price list (one query). From the search index each row holds all its columns
     * (the document); from the database (the fallback) the rest of the columns comes from one read of each kind by the
     * ids of the page, never one per row.
     *
     * @throws InvalidBackofficeProductSearch
     * @throws InvalidProductCursor
     * @throws CategoryNotFound
     */
    public function __invoke(ListBackofficeProducts $query): BackofficeProductList
    {
        $page = ($this->search)(new SearchBackofficeProducts($query->term, $query->categoryId, $query->after, $query->perPage, $query->status, $query->sort, $query->withoutImages, $query->offer));
        $imageSize = $query->listingImages ? ImageSize::Listing : ImageSize::Thumbnail;
        $rows = array_all($page->items, static fn (BackofficeProduct $product): bool => null !== $product->row)
            ? array_map(static fn (BackofficeProduct $product): ?IndexedProductRow => $product->row, $page->items)
            : $this->rowsOfTheDatabase($page->items);

        $items = [];
        foreach ($page->items as $i => $product) {
            // A product deleted between the two reads of the fallback (products are never deleted) would simply be missing.
            $row = $rows[$i];
            if (null === $row) {
                continue;
            }
            $items[] = new BackofficeProductListItem(
                $product->id,
                $product->code,
                $product->name,
                $row->publicId,
                ProductSlug::of($product->name),
                $row->status,
                new ProductCategoryRef($row->mainCategoryId, $row->mainCategoryName),
                $row->variantCount,
                null === $row->imageKey ? null : SizedImage::view($this->imageUrls, $imageSize, $row->imageKey, $row->imageAlt ?? ''),
                // The moment of the page, like the name: the position of the row in the sort, of the document the page came from.
                $product->updatedAt,
                $row->brand,
                $row->publishedAt,
                BackofficePriceRange::ofIndex($row->fromGross, $row->maxGross),
                null !== $row->fromGross,
                ProductRatingView::of($row->rating),
            );
        }

        return new BackofficeProductList($items, $page->next, $page->total, $page->degraded);
    }

    /**
     * The columns of the rows of a page of the database, from the summaries of Catalog, the offers of Cart and the ratings.
     *
     * @param list<BackofficeProduct> $products
     *
     * @return list<IndexedProductRow|null> in the order of the products, null for a product the summaries do not have
     */
    private function rowsOfTheDatabase(array $products): array
    {
        $ids = array_map(static fn (BackofficeProduct $product): string => $product->id, $products);
        $summaries = $this->source->summaries($ids);
        $offers = [] === $ids ? [] : $this->offers->of($ids);
        $ratings = [] === $ids ? [] : $this->ratings->of($ids);

        return array_map(static function (string $id) use ($summaries, $offers, $ratings): ?IndexedProductRow {
            $summary = $summaries[$id] ?? null;
            if (null === $summary) {
                return null;
            }
            $range = BackofficePriceRange::of($offers[$id] ?? null);

            return new IndexedProductRow(
                $summary['publicId'],
                $summary['status'],
                $summary['mainCategoryId'],
                $summary['mainCategoryName'],
                $summary['variantCount'],
                $summary['imageKey'],
                $summary['imageAlt'],
                $summary['brand'],
                $summary['publishedAt'],
                $range?->from,
                $range?->to,
                $ratings[$id] ?? null,
            );
        }, $ids);
    }
}
