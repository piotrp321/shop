<?php

declare(strict_types=1);

namespace App\Tests\Support\InMemory;

use App\Catalog\Application\Port\ProductRatingSource;
use App\Catalog\Application\Search\ProductRatingFacts;

/**
 * Published ratings from a map of product id => facts; a product without an entry has none.
 */
final class InMemoryProductRatings implements ProductRatingSource
{
    /**
     * @param array<string, ProductRatingFacts> $ratings
     */
    public function __construct(public array $ratings = [])
    {
    }

    public function of(array $productIds): array
    {
        return array_intersect_key($this->ratings, array_flip($productIds));
    }
}
