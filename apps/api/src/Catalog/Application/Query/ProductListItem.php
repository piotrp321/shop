<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * A product of a listing of the store. `slug` is worked out from the name ({@see \App\Catalog\Application\Address\ProductSlug}),
 * never stored; the address of the product page is `/p<publicId>-<slug>`.
 */
final readonly class ProductListItem
{
    public function __construct(
        public string $id,
        public int $publicId,
        public string $name,
        public string $slug,
        public string $shortDescription,
        public ?ImageView $image,
        public ?ProductRatingView $rating = null,
    ) {
    }
}
