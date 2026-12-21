<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\OptionFacet;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Category\CategoryNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductFacetsHandler
{
    public function __construct(
        private ProductSearch $search,
        private ListingCategories $categories,
    ) {
    }

    /**
     * @throws CategoryNotFound  when the filter names a category that is not in the database
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function __invoke(GetProductFacets $query): ProductFacets
    {
        $categoryId = null === $query->categoryId ? null : CategoryId::fromString($query->categoryId)->toString();
        $facetCategories = $this->categories->of($categoryId);

        $facets = $this->search->facets(new ProductSearchCriteria(
            1,
            1,
            $categoryId,
            $query->phrase,
            $query->options,
            $query->priceMin,
            $query->priceMax,
            $query->availableOnly,
            facetCategoryIds: array_map(static fn (CategoryNode $node): string => $node->id, $facetCategories),
            brands: $query->brands,
            parameters: $query->parameters,
        ));

        return new ProductFacets(
            ListingCategories::counted($facetCategories, $facets->categoryCounts),
            $facets->options,
            $facets->price,
            $facets->availableCount,
            $facets->total,
            $facets->reachable,
            $facets->brands,
            array_map(static fn (OptionFacet $parameter): ParameterFacet => new ParameterFacet($parameter->axis, $parameter->values), $facets->parameters),
        );
    }
}
