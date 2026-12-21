<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\SearchFacets;

/**
 * The total of a listing and its facets, which the store reads in two requests (spec D1): for the tests that compare
 * the total with the counts of the facets.
 */
final readonly class FacetsListing
{
    public function __construct(public int $total, public SearchFacets $facets)
    {
    }

    public static function of(ProductSearch $search, ProductSearchCriteria $criteria): self
    {
        return new self($search->search($criteria)->total ?? throw new \LogicException('The listing was read with its count.'), $search->facets($criteria));
    }
}
