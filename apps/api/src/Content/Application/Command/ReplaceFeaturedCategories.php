<?php

declare(strict_types=1);

namespace App\Content\Application\Command;

final readonly class ReplaceFeaturedCategories
{
    /**
     * @param list<string> $categoryIds
     * @param int          $expectedVersion 0 when no list is stored yet
     */
    public function __construct(public array $categoryIds, public int $expectedVersion)
    {
    }
}
