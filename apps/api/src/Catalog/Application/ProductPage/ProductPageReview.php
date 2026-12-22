<?php

declare(strict_types=1);

namespace App\Catalog\Application\ProductPage;

/**
 * A published review shown on the page of a product.
 */
final readonly class ProductPageReview
{
    public function __construct(
        public string $id,
        public string $authorName,
        public int $rating,
        public ?string $body,
        public \DateTimeImmutable $publishedAt,
    ) {
    }
}
