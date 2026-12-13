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
     * The page comes from the search of the price list (one query), the rest of the columns from a second query by the
     * ids of the page.
     *
     * @throws InvalidBackofficeProductSearch
     * @throws InvalidProductCursor
     * @throws CategoryNotFound
     */
    public function __invoke(ListBackofficeProducts $query): BackofficeProductList
    {
        $page = ($this->search)(new SearchBackofficeProducts($query->term, $query->categoryId, $query->after, $query->perPage, $query->status, $query->sort, $query->withoutImages, $query->offer));
        $ids = array_map(static fn (BackofficeProduct $product): string => $product->id, $page->items);
        // One read of each kind for the whole page, never one per row; the same from the index and from the database.
        $summaries = $this->source->summaries($ids);
        $offers = [] === $ids ? [] : $this->offers->of($ids);
        $ratings = [] === $ids ? [] : $this->ratings->of($ids);
        $imageSize = $query->listingImages ? ImageSize::Listing : ImageSize::Thumbnail;

        $items = [];
        foreach ($page->items as $product) {
            // A product deleted between the two reads (products are never deleted) would simply be missing.
            $summary = $summaries[$product->id] ?? null;
            if (null === $summary) {
                continue;
            }
            $items[] = new BackofficeProductListItem(
                $product->id,
                $product->code,
                $product->name,
                $summary['publicId'],
                ProductSlug::of($product->name),
                $summary['status'],
                new ProductCategoryRef($summary['mainCategoryId'], $summary['mainCategoryName']),
                $summary['variantCount'],
                null === $summary['imageKey'] ? null : SizedImage::view($this->imageUrls, $imageSize, $summary['imageKey'], $summary['imageAlt'] ?? ''),
                // The moment of the page, like the name: the position of the row in the sort, of the document the page came from.
                $product->updatedAt,
                $summary['brand'],
                $summary['publishedAt'],
                BackofficePriceRange::of($offers[$product->id] ?? null),
                null !== ($offers[$product->id] ?? null) && null !== $offers[$product->id]->fromGross,
                ProductRatingView::of($ratings[$product->id] ?? null),
            );
        }

        return new BackofficeProductList($items, $page->next, $page->total, $page->degraded);
    }
}
