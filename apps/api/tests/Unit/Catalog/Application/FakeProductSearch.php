<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\ProductSuggestion;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Application\Search\SearchResult;

/**
 * Returns the given documents as one page, the given facets, suggestions and similar products, and records the last
 * call.
 */
final class FakeProductSearch implements ProductSearch
{
    public ?ProductSearchCriteria $lastCriteria = null;
    public ?string $lastPhrase = null;
    public ?string $lastProductId = null;

    /**
     * @param list<ProductDocument> $items
     * @param int|null              $reachable the matches inside the result window; all of them when null
     */
    public function __construct(
        private readonly array $items = [],
        private readonly int $total = 0,
        private readonly SearchFacets $facets = new SearchFacets([], [], null, 0),
        private readonly ?int $reachable = null,
        /** @var list<ProductDocument> */
        private readonly array $related = [],
    ) {
    }

    public function search(ProductSearchCriteria $criteria): SearchResult
    {
        $this->lastCriteria = $criteria;

        return $criteria->count ? new SearchResult($this->items, $this->total, $this->reachable ?? $this->total) : new SearchResult($this->items, null, null);
    }

    public function facets(ProductSearchCriteria $criteria): SearchFacets
    {
        $this->lastCriteria = $criteria;

        return $this->facets;
    }

    public function suggest(string $phrase, int $limit): array
    {
        $this->lastPhrase = $phrase;

        return array_map(
            static fn (ProductDocument $item): ProductSuggestion => new ProductSuggestion($item->id, $item->publicId, $item->name, $item->brand, $item->mainImage),
            \array_slice($this->items, 0, $limit),
        );
    }

    public function similar(string $productId, int $limit): array
    {
        $this->lastProductId = $productId;

        return \array_slice($this->related, 0, $limit);
    }
}
