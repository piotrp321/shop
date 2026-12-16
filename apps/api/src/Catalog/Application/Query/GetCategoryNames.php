<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The names of categories by id, for the promotions of a category in Pricing; an unknown id is absent.
 */
final readonly class GetCategoryNames
{
    /**
     * @param list<string> $categoryIds validated UUIDs
     */
    public function __construct(public array $categoryIds)
    {
    }
}
