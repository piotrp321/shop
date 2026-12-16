<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

final readonly class FeaturedCategoriesView
{
    /**
     * @param list<string> $categoryIds
     */
    public function __construct(public array $categoryIds, public int $version)
    {
    }
}
