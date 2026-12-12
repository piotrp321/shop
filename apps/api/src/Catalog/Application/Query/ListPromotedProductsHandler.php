<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Address\ProductSlug;
use App\Catalog\Application\Image\ListingImage;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\ProductRatingSource;
use App\Catalog\Application\Port\PromotedProduct;
use App\Catalog\Application\Port\PromotedProducts;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListPromotedProductsHandler
{
    public function __construct(
        private PromotedProducts $products,
        private ProductRatingSource $ratings,
        private ImageUrlGenerator $imageUrls,
    ) {
    }

    /**
     * @return list<ProductListItem>
     *
     * @throws \InvalidArgumentException when a variant id is not a UUID
     */
    public function __invoke(ListPromotedProducts $query): array
    {
        if ([] === $query->variantIds) {
            return [];
        }
        $products = $this->products->of($query->variantIds, min($query->limit, ListPromotedProducts::MAX_LIMIT));
        $ratings = $this->ratings->of(array_map(static fn (PromotedProduct $product): string => $product->id, $products));

        return array_map(fn (PromotedProduct $product): ProductListItem => new ProductListItem(
            $product->id,
            $product->publicId,
            $product->name,
            ProductSlug::of($product->name),
            $product->shortDescription,
            null === $product->mainImage ? null : ListingImage::view($this->imageUrls, $product->mainImage['key'], $product->mainImage['alt']),
            ProductRatingView::of($ratings[$product->id] ?? null),
        ), $products);
    }
}
