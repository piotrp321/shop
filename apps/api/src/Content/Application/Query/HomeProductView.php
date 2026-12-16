<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

/**
 * A product tile of a section of the home page, in the shape of the `ProductListItem` of the listing (the same
 * fields, so the store draws it with the same card).
 */
final readonly class HomeProductView
{
    public function __construct(
        public string $id,
        public int $publicId,
        public string $name,
        public string $slug,
        public string $shortDescription,
        public ?ImageData $image,
        public ?HomeProductRatingView $rating,
    ) {
    }
}
