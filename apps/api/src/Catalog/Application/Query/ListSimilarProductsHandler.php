<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Product\ProductId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListSimilarProductsHandler
{
    public function __construct(private ProductSearch $search, private ProductListItems $items)
    {
    }

    /**
     * @return list<ProductListItem>
     *
     * @throws \InvalidArgumentException when the id is not a UUID
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function __invoke(ListSimilarProducts $query): array
    {
        return array_map(
            $this->items->of(...),
            $this->search->similar(ProductId::fromString($query->productId)->toString(), ListSimilarProducts::LIMIT),
        );
    }
}
