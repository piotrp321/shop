<?php

declare(strict_types=1);

namespace App\Catalog\Application\ProductPage;

/**
 * The first page of the published reviews of a product with the summary of its ratings, as the review module
 * computes them (the answer of GET /api/v1/products/{productId}/reviews). Catalog only carries it.
 */
final readonly class ProductPageReviews
{
    /**
     * @param list<array{rating: int, count: int, percent: int}> $stars the number and share of each rating, 5 to 1
     * @param list<ProductPageReview>                            $items the latest published first
     */
    public function __construct(
        public ?float $average,
        public int $count,
        public array $stars,
        public array $items,
        public ?int $nextPage,
    ) {
    }
}
