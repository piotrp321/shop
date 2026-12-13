<?php

declare(strict_types=1);

namespace App\Catalog\Application\Search;

/**
 * A product suggested while typing: only the fields of the suggestion (Z8 reads only them from the _source, never the
 * variants).
 */
final readonly class ProductSuggestion
{
    /**
     * @param array{key: string, alt: string}|null $mainImage
     */
    public function __construct(
        public string $id,
        public int $publicId,
        public string $name,
        public ?string $brand,
        public ?array $mainImage,
    ) {
    }
}
