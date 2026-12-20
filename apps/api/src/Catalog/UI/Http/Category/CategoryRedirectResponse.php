<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

final readonly class CategoryRedirectResponse
{
    public function __construct(
        public string $path,
    ) {
    }
}
