<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\FeaturedCategoriesView;

final readonly class FeaturedCategoriesResponse
{
    /**
     * @param list<string> $categoryIds
     */
    public function __construct(
        public array $categoryIds,
        public int $version,
    ) {
    }

    public static function of(FeaturedCategoriesView $categories): self
    {
        return new self($categories->categoryIds, $categories->version);
    }
}
