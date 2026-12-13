<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * A product suggested while typing; the address of its page is `/p<publicId>-<slug>`.
 */
final readonly class SuggestedProduct
{
    public function __construct(
        public string $id,
        public int $publicId,
        public string $name,
        public string $slug,
        public ?string $brand,
        public ?ImageView $image,
    ) {
    }
}
