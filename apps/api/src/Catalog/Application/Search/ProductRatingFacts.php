<?php

declare(strict_types=1);

namespace App\Catalog\Application\Search;

/**
 * The published ratings of a product for its tile: the average in tenths (47 for 4.7) and the count, both computed by
 * the module of the reviews, never here.
 */
final readonly class ProductRatingFacts
{
    public function __construct(public int $averageTenths, public int $count)
    {
    }
}
