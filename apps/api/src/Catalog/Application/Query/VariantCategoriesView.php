<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

final readonly class VariantCategoriesView
{
    /**
     * @param list<string> $categoryIds the categories of the product and their ancestors, each once
     */
    public function __construct(
        public string $variantId,
        public string $productId,
        public array $categoryIds,
    ) {
    }
}
