<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Search\ProductRatingFacts;

/**
 * The published ratings of a product on its tile, as the module of the reviews computed them.
 */
final readonly class ProductRatingView
{
    public function __construct(public float $average, public int $count)
    {
    }

    public static function of(?ProductRatingFacts $facts): ?self
    {
        return null === $facts ? null : new self($facts->averageTenths / 10, $facts->count);
    }
}
