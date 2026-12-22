<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\ProductDetailsSource;
use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListSimilarProductsHandler
{
    public function __construct(private ProductDetailsSource $products, private ProductSearch $search, private ProductListItems $items)
    {
    }

    /**
     * @return list<ProductListItem> none for a number that names no published product
     *
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function __invoke(ListSimilarProducts $query): array
    {
        // The index does not search by the public number, so the id comes from the database.
        $id = $this->products->publishedIdByPublicId($query->publicId);

        return null === $id ? [] : array_map($this->items->of(...), $this->search->similar($id, ListSimilarProducts::LIMIT));
    }
}
