<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Catalog;

use App\Catalog\Application\Port\ProductRatingSource;
use App\Catalog\Application\Search\ProductRatingFacts;
use App\Review\Domain\ProductRatings;

/**
 * The published ratings for the search index of Catalog, computed by Review (ProductRating), one read per batch.
 */
final readonly class ReviewProductRatingSource implements ProductRatingSource
{
    public function __construct(private ProductRatings $ratings)
    {
    }

    public function of(array $productIds): array
    {
        $facts = [];
        foreach ($this->ratings->of($productIds) as $productId => $rating) {
            $tenths = $rating->averageTenths();
            if (null !== $tenths) {
                $facts[$productId] = new ProductRatingFacts($tenths, $rating->count());
            }
        }

        return $facts;
    }
}
