<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

final readonly class ProductPageKeys
{
    /**
     * @param list<string> $categoryIds the categories of the product and their ancestors, in lowercase
     */
    public function __construct(
        public string $productId,
        public string $slug,
        public array $categoryIds,
    ) {
    }
}
