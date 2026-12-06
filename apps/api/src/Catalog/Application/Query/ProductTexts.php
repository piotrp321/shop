<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The texts of a product that the panel edits and the product list does not carry.
 */
final readonly class ProductTexts
{
    public function __construct(
        public string $brand,
        public string $shortDescription,
        public string $description,
    ) {
    }
}
