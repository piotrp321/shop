<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\BackofficeProductSource;
use App\Catalog\Application\Port\ProductIndexStatus;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Domain\Product\ProductNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductSearchStatusHandler
{
    public function __construct(
        private BackofficeProductSource $products,
        private ProductIndexStatus $index,
    ) {
    }

    /**
     * The product must exist in the database (the source of truth); the index then says which version of it a search
     * sees. A product the index does not hold yet, or holds at an older version, is not indexed.
     *
     * @throws ProductNotFound   when there is no product with the id, or the id is no id
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function __invoke(GetProductSearchStatus $query): ProductSearchStatus
    {
        try {
            $id = ProductId::fromString($query->productId)->toString();
        } catch (\InvalidArgumentException) {
            throw new ProductNotFound();
        }
        if ([] === $this->products->summaries([$id])) {
            throw new ProductNotFound();
        }

        $version = $this->index->indexedVersion($id);

        return new ProductSearchStatus(null !== $version && $version >= $query->version);
    }
}
