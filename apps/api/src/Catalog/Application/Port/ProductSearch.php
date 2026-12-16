<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\ProductSuggestion;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchResult;
use App\Catalog\Application\Search\SearchUnavailable;

interface ProductSearch
{
    /**
     * The page of products matching the criteria, with the total; the facets are {@see facets()}. A page past the end
     * gives an empty list with the real total.
     *
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function search(ProductSearchCriteria $criteria): SearchResult;

    /**
     * The facets of the products matching the criteria; the page, its size and the sort play no part
     * (docs/features/search-completeness/spec.md, D1).
     *
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function facets(ProductSearchCriteria $criteria): SearchFacets;

    /**
     * At most $limit published products whose name or brand has every word of the phrase, the last one as the beginning
     * of a word (Z8), best first.
     *
     * @return list<ProductSuggestion>
     *
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function suggest(string $phrase, int $limit): array;

    /**
     * At most $limit published, purchasable products of the main category of the product, with a "from" price of 50 to
     * 200% of its own, ranked by the same brand and the filterable parameters they share (Z9); none when the product is
     * not published or has no price.
     *
     * @param string $productId a UUID
     *
     * @return list<ProductDocument>
     *
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function similar(string $productId, int $limit): array;
}
