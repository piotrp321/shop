<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ProductCategoryRef;

final readonly class ProductCategoryResponse
{
    public function __construct(
        public string $id,
        public string $name,
    ) {
    }

    public static function of(ProductCategoryRef $category): self
    {
        return new self($category->id, $category->name);
    }
}
