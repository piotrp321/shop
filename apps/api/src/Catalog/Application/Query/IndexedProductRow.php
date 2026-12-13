<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Search\ProductRatingFacts;

/**
 * The columns of a row of the panel's product list besides the name, the code and the moment of change, as the document of
 * the search index holds them (docs/features/admin-products/spec.md): a page from the index needs no other read.
 */
final readonly class IndexedProductRow
{
    public function __construct(
        public int $publicId,
        public string $status,
        public string $mainCategoryId,
        public string $mainCategoryName,
        public int $variantCount,
        public ?string $imageKey,
        public ?string $imageAlt,
        public ?string $brand,
        public ?\DateTimeImmutable $publishedAt,
        /** The "from" price of the offer in grosze; null when nothing can be bought. */
        public ?int $fromGross,
        /** The highest gross price of a variant that can be bought, in grosze; null without one. */
        public ?int $maxGross,
        public ?ProductRatingFacts $rating,
    ) {
    }
}
