<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Port\ProductSnapshots;
use App\Catalog\Application\Query\BackofficeOfferFilter;
use App\Catalog\Application\Query\BackofficeProduct;
use App\Catalog\Application\Query\IndexedProductRow;
use App\Catalog\Application\Query\ProductCursor;
use App\Catalog\Application\Query\ProductSnapshotPage;
use App\Catalog\Application\Query\ProductSort;
use App\Catalog\Application\Search\ProductRatingFacts;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchIndexOutdated;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Category\CategoryPath;
use App\Catalog\Domain\Product\ProductCode;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Domain\Product\Sku;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Export\ExportSnapshotLost;
use Elastic\Elasticsearch\Client;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The pages and the counts of the product list of the panel from the search index, on the alias `products` (drafts too;
 * docs/features/admin-queries/spec.md, "Zapytanie panelu"): only filters, no scoring, sorted by `[name_order | updated_at,
 * id]` in the direction of the sort and paged with `search_after`, so the cost of a page does not depend on how deep it is.
 * The rows are the same as those of DbalBackofficeProductSource, with the same cursor (the position after a product by its
 * name or the moment of its last change, and its id): the key `name_order` of the cursor is computed here from the name in
 * the cursor with the same {@see ProductNameOrder} that writes it to the index, so a cursor issued by either source works on
 * the other. Every column of a row comes from the hit (docs/features/admin-products/spec.md): the row shows the document,
 * so the cursor made of the last row is that document's position even when the database has a newer name, and a page reads
 * nothing from the database.
 *
 * The index is checked against the current definition first: an index of an older one has no fields to filter and sort
 * by, and the query would silently find nothing ({@see SearchIndexOutdated}).
 *
 * It is not the port of the list: IndexFirstBackofficeProductSource falls back to the database. It is the port of the snapshots of the exports ({@see ProductSnapshots}), with the same filters: a point in time
 * opened on the alias at the first page (after the same check of the definition), read by `[id, _shard_doc]` with
 * `search_after`, its `keep_alive` renewed by every page; the cursor holds the id of the point in time and the sort values
 * of the last hit. A point in time Elasticsearch no longer has (expired, closed, or its index deleted by a rebuild) answers
 * 404, which ends the export ({@see ExportSnapshotLost}).
 */
final readonly class ElasticsearchBackofficeProductSource implements ProductSnapshots
{
    private const int MICROSECONDS = 1_000_000;

    /** How long a snapshot lives without a page: more than the longest pause between two pages of an export (a retry included). */
    private const string KEEP_ALIVE = '5m';

    /** The fields of the _source a row of the list is made of ({@see rowOf()}); the moment and the "from" price come from the doc values. */
    private const array ROW_FIELDS = ['name', 'code', 'public_id', 'status', 'main_category_id', 'main_category_name', 'variant_count', 'main_image', 'brand', 'published_at', 'from_gross', 'max_gross', 'rating'];

    public function __construct(
        private Client $client,
        private string $alias,
        private ProductIndexDefinition $definition,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @return list<BackofficeProduct> at most $limit products in the order of the sort, the ones after the cursor
     *
     * @throws \InvalidArgumentException when $limit is under 1 or the cursor is of another sort
     * @throws SearchUnavailable
     * @throws SearchIndexError
     * @throws SearchIndexOutdated
     */
    public function page(?string $term, ?CategoryPath $category, ?ProductStatus $status, ?ProductCursor $after, ProductSort $sort, int $limit, bool $withoutImages = false, BackofficeOfferFilter $offer = new BackofficeOfferFilter()): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The page limit must be at least 1.');
        }
        if (null !== $after && $after->sort !== $sort) {
            throw new \InvalidArgumentException('The cursor is of another sort.');
        }
        $this->assertCurrentDefinition();

        $direction = $sort->isDescending() ? 'desc' : 'asc';
        $body = [
            'size' => $limit,
            'track_total_hits' => false,
            '_source' => self::ROW_FIELDS,
            'docvalue_fields' => ['updated_at', 'from_gross'],
            'query' => ['bool' => ['filter' => $this->filters($term, self::categoryId($category), $status, $withoutImages, $offer)]],
            'sort' => [match (true) {
                $sort->byPrice() => ProductOfferClauses::priceSort($sort->isDescending()),
                $sort->byUpdatedAt() => ['updated_at' => ['order' => $direction]],
                default => ['name_order' => ['order' => $direction]],
            }, ['id' => ['order' => $direction]]],
        ];
        if (null !== $after) {
            $body['search_after'] = [self::searchAfter($after), $after->id];
        }

        return $this->hitsOf($this->search('search the product list', $body));
    }

    /**
     * How many products match the filters of {@see page()}, whatever the cursor: counted up to $limit, with the semantics of
     * BoundedCount (the index counts exactly up to $limit + 1 matches).
     *
     * @throws SearchUnavailable
     * @throws SearchIndexError
     * @throws SearchIndexOutdated
     */
    public function count(?string $term, ?CategoryPath $category, ?ProductStatus $status, bool $withoutImages = false, int $limit = 10_000, BackofficeOfferFilter $offer = new BackofficeOfferFilter()): BoundedCount
    {
        $this->assertCurrentDefinition();

        $response = $this->search('count the product list', [
            'size' => 0,
            'track_total_hits' => $limit + 1,
            '_source' => false,
            'query' => ['bool' => ['filter' => $this->filters($term, self::categoryId($category), $status, $withoutImages, $offer)]],
        ]);
        $total = \is_array($response['hits'] ?? null) && \is_array($response['hits']['total'] ?? null) ? ($response['hits']['total']['value'] ?? null) : null;
        if (!\is_int($total)) {
            throw new SearchIndexError('Elasticsearch returned a count response without a total.');
        }

        return BoundedCount::ofRowsRead(min($total, $limit + 1), $limit);
    }

    public function read(?string $term, ?string $categoryId, ?ProductStatus $status, bool $withoutImages, ?array $cursor, int $limit, BackofficeOfferFilter $offer = new BackofficeOfferFilter()): ProductSnapshotPage
    {
        if (null === $cursor) {
            $this->assertCurrentDefinition();
            $opened = ElasticsearchErrorClassifier::request(
                'open a point in time of the product index',
                fn () => $this->client->openPointInTime(['index' => $this->alias, 'keep_alive' => self::KEEP_ALIVE]),
            )->asArray();
            $pit = $opened['id'] ?? null;
            if (!\is_string($pit)) {
                throw new SearchIndexError('Elasticsearch opened a point in time without an id.');
            }
            $after = null;
        } else {
            [$pit, $after] = self::snapshotOf($cursor);
        }

        $body = [
            'size' => $limit,
            'track_total_hits' => false,
            '_source' => false,
            'query' => ['bool' => ['filter' => $this->filters($term, $categoryId, $status, $withoutImages, $offer)]],
            'pit' => ['id' => $pit, 'keep_alive' => self::KEEP_ALIVE],
            // `_shard_doc` makes the order total within the point in time (the id alone is unique too).
            'sort' => [['id' => ['order' => 'asc']], ['_shard_doc' => ['order' => 'asc']]],
        ];
        if (null !== $after) {
            $body['search_after'] = $after;
        }
        $response = ElasticsearchErrorClassifier::request('read a point in time of the product index', fn () => $this->client->search(['allow_partial_search_results' => false, 'body' => SearchStatsGroup::PanelExport->on($body)]), [404, 503]);
        $result = $response->asArray();
        if (404 === $response->getStatusCode()) {
            throw new ExportSnapshotLost('The point in time of the product index is gone (expired or closed).');
        }
        if (503 === $response->getStatusCode()) {
            // A deleted index fails every shard of the point in time as unavailable: gone for good only when the index is.
            if ($this->anyFailedIndexDeleted($result)) {
                throw new ExportSnapshotLost('The index of the point in time of the product index was deleted.');
            }

            throw new SearchUnavailable('Elasticsearch rejected the request (read a point in time of the product index): 503 '.ElasticsearchErrorClassifier::describe($result['error'] ?? null));
        }
        $result = ElasticsearchErrorClassifier::whole('read a point in time of the product index', $result);
        $hits = \is_array($result['hits'] ?? null) ? ($result['hits']['hits'] ?? null) : null;
        if (!\is_array($hits)) {
            throw new SearchIndexError('Elasticsearch returned a search response without hits.');
        }

        $ids = [];
        foreach ($hits as $hit) {
            $id = \is_array($hit) ? ($hit['_id'] ?? null) : null;
            $sort = \is_array($hit) ? ($hit['sort'] ?? null) : null;
            if (!\is_string($id) || !\is_array($sort) || !array_is_list($sort)) {
                throw new SearchIndexError('A hit of a point in time of the product index has no id or sort values.');
            }
            $ids[] = $id;
            $after = $sort;
        }
        // Elasticsearch may answer with another id of the point in time: the next page must use it.
        $next = \is_string($result['pit_id'] ?? null) ? $result['pit_id'] : $pit;

        return new ProductSnapshotPage($ids, ['pit' => $next, 'after' => $after], \count($ids) < $limit);
    }

    public function release(array $cursor): void
    {
        $pit = $cursor['pit'] ?? null;
        if (!\is_string($pit)) {
            return;
        }
        try {
            // 404: already gone (expired, closed before, or its index deleted).
            ElasticsearchErrorClassifier::request('close a point in time of the product index', fn () => $this->client->closePointInTime(['body' => ['id' => $pit]]), [404]);
        } catch (\Throwable $e) {
            $this->logger->warning('The point in time of an export could not be closed; it expires on its own.', ['exception' => $e]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filters(?string $term, ?string $categoryId, ?ProductStatus $status, bool $withoutImages, BackofficeOfferFilter $offer = new BackofficeOfferFilter()): array
    {
        $filters = [];
        if (null !== $term) {
            // The grams of the name in lower case, one position after another: the name has the phrase as a part of it,
            // like `name ILIKE '%phrase%'` (the characters of a pattern have no meaning in either).
            $name = ['match_phrase' => ['name.ng' => ['query' => $term]]];
            // Or the product whose code, or the code of a variant (SKU), is the term by the rule of the code (the same as
            // ProductByCode of the database: `namiot-1` finds NAMIOT-1, a term that breaks the rule finds no code).
            $exact = array_values(array_filter([self::exact('code', self::productCode($term)), self::exact('skus', self::sku($term))]));
            $filters[] = [] === $exact ? $name : ['bool' => ['should' => [$name, ...$exact], 'minimum_should_match' => 1]];
        }
        if (null !== $categoryId) {
            // The category and its subcategories: the field holds the main and the additional categories with their ancestors.
            $filters[] = ['term' => ['category_ancestor_ids' => strtolower($categoryId)]];
        }
        if (null !== $status) {
            $filters[] = ['term' => ['status' => $status->value]];
        }
        if ($withoutImages) {
            $filters[] = ['term' => ['has_images' => false]];
        }
        // The conditions of the listing of the store, without its status: the panel lists the drafts too.
        if (null !== $offer->purchasable) {
            $filters[] = ProductOfferClauses::purchasable($offer->purchasable);
        }
        if (null !== $offer->priceMin || null !== $offer->priceMax) {
            $filters[] = ProductOfferClauses::buyablePrice($offer->priceMin, $offer->priceMax);
        }
        if ([] !== $offer->brands) {
            $filters[] = ProductOfferClauses::brands($offer->brands);
        }

        return $filters;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function search(string $operation, array $body): array
    {
        /** @var array<string, mixed> $response */
        $response = ElasticsearchErrorClassifier::whole($operation, ElasticsearchErrorClassifier::request($operation, fn () => $this->client->search(['index' => $this->alias, 'allow_partial_search_results' => false, 'body' => SearchStatsGroup::PanelProducts->on($body)]))->asArray());

        return $response;
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return list<BackofficeProduct> in the order of the hits
     */
    private function hitsOf(array $response): array
    {
        $hits = \is_array($response['hits'] ?? null) ? ($response['hits']['hits'] ?? null) : null;
        if (!\is_array($hits)) {
            throw new SearchIndexError('Elasticsearch returned a search response without hits.');
        }

        $products = [];
        foreach ($hits as $hit) {
            $id = \is_array($hit) ? ($hit['_id'] ?? null) : null;
            $source = \is_array($hit) && \is_array($hit['_source'] ?? null) ? $hit['_source'] : [];
            $moments = \is_array($hit) && \is_array($hit['fields'] ?? null) ? ($hit['fields']['updated_at'] ?? null) : null;
            $moment = \is_array($moments) ? ($moments[0] ?? null) : null;
            $name = $source['name'] ?? null;
            $code = $source['code'] ?? null;
            if (!\is_string($id) || !\is_string($name) || !\is_string($code) || !\is_int($moment)) {
                throw new SearchIndexError('A hit of the product list has no id, name, code or moment of change.');
            }
            $prices = \is_array($hit['fields']['from_gross'] ?? null) ? $hit['fields']['from_gross'] : [];
            $products[] = new BackofficeProduct($id, $code, $name, self::moment($moment), \is_int($prices[0] ?? null) ? $prices[0] : null, self::rowOf($source));
        }

        return $products;
    }

    /**
     * @param array<mixed> $source the fields {@see ROW_FIELDS} of a hit, as ProductIndexDefinition::source() writes them
     */
    private static function rowOf(array $source): IndexedProductRow
    {
        $publicId = $source['public_id'] ?? null;
        $status = $source['status'] ?? null;
        $categoryId = $source['main_category_id'] ?? null;
        $categoryName = $source['main_category_name'] ?? null;
        $variantCount = $source['variant_count'] ?? null;
        $image = $source['main_image'] ?? null;
        $brand = $source['brand'] ?? null;
        $publishedAt = $source['published_at'] ?? null;
        $fromGross = $source['from_gross'] ?? null;
        $maxGross = $source['max_gross'] ?? null;
        $rating = $source['rating'] ?? null;
        if (!\is_int($publicId) || !\is_string($status) || !\is_string($categoryId) || !\is_string($categoryName) || !\is_int($variantCount)
            || !(null === $image || (\is_array($image) && \is_string($image['key'] ?? null) && \is_string($image['alt'] ?? null)))
            || !(null === $brand || \is_string($brand)) || !(null === $publishedAt || \is_int($publishedAt)) || !(null === $fromGross || \is_int($fromGross)) || !(null === $maxGross || \is_int($maxGross))
            || !(null === $rating || (\is_array($rating) && \is_int($rating['average_tenths'] ?? null) && \is_int($rating['count'] ?? null)))
        ) {
            throw new SearchIndexError('A hit of the product list does not hold the fields of its row.');
        }

        return new IndexedProductRow(
            $publicId,
            $status,
            $categoryId,
            $categoryName,
            $variantCount,
            null === $image ? null : $image['key'],
            null === $image ? null : $image['alt'],
            $brand,
            null === $publishedAt ? null : self::moment($publishedAt),
            $fromGross,
            $maxGross,
            null === $rating || $rating['count'] < 1 ? null : new ProductRatingFacts($rating['average_tenths'], $rating['count']),
        );
    }

    /**
     * @return array{term: array<string, string>}|null
     */
    private static function exact(string $field, ?string $value): ?array
    {
        return null === $value ? null : ['term' => [$field => $value]];
    }

    private static function productCode(string $term): ?string
    {
        try {
            return ProductCode::optional($term)?->value();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private static function sku(string $term): ?string
    {
        try {
            return Sku::optional($term)?->value();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @throws SearchIndexOutdated when an index behind the alias was built from another definition
     */
    private function assertCurrentDefinition(): void
    {
        $mappings = ElasticsearchErrorClassifier::request('read the mapping of the product index', fn () => $this->client->indices()->getMapping(['index' => $this->alias, 'filter_path' => '*.mappings._meta']))->asArray();
        if ([] === $mappings) {
            throw new SearchIndexOutdated('The product index has no mapping to check.');
        }
        foreach ($mappings as $index => $mapping) {
            $hash = \is_array($mapping) && \is_array($mapping['mappings'] ?? null) && \is_array($mapping['mappings']['_meta'] ?? null) ? ($mapping['mappings']['_meta']['definition_hash'] ?? null) : null;
            if ($hash !== $this->definition->hash()) {
                throw new SearchIndexOutdated(\sprintf('The index "%s" was built from another index definition. Run catalog:reindex to rebuild it with the current one.', $index));
            }
        }
    }

    /**
     * @param array<mixed> $error the answer of a failed search
     */
    private function anyFailedIndexDeleted(array $error): bool
    {
        $shards = \is_array($error['error'] ?? null) ? ($error['error']['failed_shards'] ?? null) : null;
        foreach (\is_array($shards) ? $shards : [] as $shard) {
            $index = \is_array($shard) ? ($shard['index'] ?? null) : null;
            if (\is_string($index) && !ElasticsearchErrorClassifier::request('check the index of a point in time', fn () => $this->client->indices()->exists(['index' => $index]), [404])->asBool()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $cursor
     *
     * @return array{string, list<mixed>|null} the id of the point in time and the sort values to read after
     */
    private static function snapshotOf(array $cursor): array
    {
        $pit = $cursor['pit'] ?? null;
        $after = $cursor['after'] ?? null;
        if (!\is_string($pit) || '' === $pit || (null !== $after && (!\is_array($after) || !array_is_list($after)))) {
            throw new \InvalidArgumentException('The cursor is not one of a snapshot of the product index.');
        }

        return [$pit, $after];
    }

    /**
     * The first sort value of the cursor as the index sorts: a product without a price is where `missing: _last` puts
     * it, the largest long going up and the smallest going down.
     */
    private static function searchAfter(ProductCursor $after): int|string
    {
        return match (true) {
            $after->value instanceof \DateTimeImmutable => self::microseconds($after->value),
            \is_int($after->value) => ProductCursor::NO_PRICE === $after->value ? ($after->sort->isDescending() ? \PHP_INT_MIN : \PHP_INT_MAX) : $after->value,
            default => ProductNameOrder::of($after->value),
        };
    }

    private static function categoryId(?CategoryPath $category): ?string
    {
        if (null === $category) {
            return null;
        }
        $ids = $category->ancestorIds();

        return $ids[array_key_last($ids)]->toString();
    }

    private static function microseconds(\DateTimeImmutable $moment): int
    {
        return (int) $moment->format('U') * self::MICROSECONDS + (int) $moment->format('u');
    }

    private static function moment(int $microseconds): \DateTimeImmutable
    {
        $seconds = intdiv($microseconds, self::MICROSECONDS);
        $rest = $microseconds - $seconds * self::MICROSECONDS;
        if ($rest < 0) {
            --$seconds;
            $rest += self::MICROSECONDS;
        }

        return new \DateTimeImmutable('@'.$seconds)->modify(\sprintf('+%d microseconds', $rest));
    }
}
