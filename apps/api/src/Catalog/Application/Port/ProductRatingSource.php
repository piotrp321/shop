<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Search\ProductRatingFacts;

/**
 * The published ratings of products for the search index. Catalog never computes them: the adapter asks the module of
 * the reviews.
 */
interface ProductRatingSource
{
    /**
     * @param list<string> $productIds product UUIDs in lower case, any number
     *
     * @return array<string, ProductRatingFacts> by product id; a product without published ratings is missing
     */
    public function of(array $productIds): array;
}
