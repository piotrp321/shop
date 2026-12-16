<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Address\ProductSlug;
use App\Catalog\Application\Image\ListingImage;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Search\ProductDocument;

/**
 * A document of the search index as a product of a store listing: the listing, the similar products.
 */
final readonly class ProductListItems
{
    public function __construct(private ImageUrlGenerator $imageUrls)
    {
    }

    public function of(ProductDocument $document): ProductListItem
    {
        return new ProductListItem(
            $document->id,
            $document->publicId,
            $document->name,
            ProductSlug::of($document->name),
            $document->shortDescription,
            null === $document->mainImage ? null : ListingImage::view($this->imageUrls, $document->mainImage['key'], $document->mainImage['alt']),
            ProductRatingView::of($document->rating),
        );
    }
}
