<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Category\CategoryNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListProductsHandler
{
    public function __construct(
        private ProductSearch $search,
        private ProductListItems $items,
        private ListingCategories $categories,
    ) {
    }

    /**
     * @throws CategoryNotFound  when the filter names a category that is not in the database
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function __invoke(ListProducts $query): ProductPage
    {
        // The canonical (lower case) form is the only one used below: the tree and the index hold ids that way.
        $categoryId = null === $query->categoryId ? null : CategoryId::fromString($query->categoryId)->toString();
        // The tree decides whether the filter category exists.
        $this->categories->of($categoryId);

        $result = $this->search->search(new ProductSearchCriteria(
            $query->page,
            $query->perPage,
            $categoryId,
            $query->phrase,
            $query->options,
            $query->priceMin,
            $query->priceMax,
            $query->availableOnly,
            $query->sort,
            brands: $query->brands,
            parameters: $query->parameters,
            count: $query->count,
        ));

        return new ProductPage(
            array_map($this->items->of(...), $result->items),
            $query->page,
            $query->perPage,
            $result->total,
            null === $result->reachable ? null : (int) ceil($result->reachable / $query->perPage),
        );
    }
}
