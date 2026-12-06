<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\ProductSort;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
use App\Catalog\Infrastructure\Search\ProductSearchQuery;
use Elastic\Elasticsearch\Response\Elasticsearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The requests of a listing to Elasticsearch (spec search, M2, "Zapytanie", "Fasety", "Scenariusze błędów"): one
 * `_msearch` with the page of results and the facets grouped by their conditions, more `_msearch` only for a group with
 * more distinct tokens than the size of `terms` and for a phrase that matches nothing exactly (searched again with
 * typos), and an error of any part is the error of the whole listing.
 */
final class ListingRequestTest extends TestCase
{
    use UsesTemporarySearchAlias;

    protected function setUp(): void
    {
        $this->maintenance()->setup();
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(10.0), $this->alias());
        foreach (EdgeCaseCatalog::products() as $document) {
            $indexer->index($document);
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }

    public function testAListingIsOneMultiSearchWithThePageAndFacetSearchesOfSizeZero(): void
    {
        $http = $this->recording();

        $this->search($http)->search(new ProductSearchCriteria(1, 4, facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));

        self::assertSame(['POST /'.$this->alias().'-published/_msearch'], $http->paths());
        [$searches] = $http->multiSearches();
        [$page, $facets, $lowest, $highest, $brands, $parameters] = $searches;
        self::assertCount(6, $searches);
        self::assertSame(4, $page['size']);
        self::assertArrayNotHasKey('aggs', $page);
        self::assertArrayNotHasKey('post_filter', $page);
        // Categories, axes, values and availability from one terms aggregation over the tokens.
        self::assertSame(0, $facets['size']);
        self::assertSame(['tokens'], array_keys(self::map($facets['aggs'])));
        // The price range without options: the lowest "from" price and the highest price of a buyable product.
        self::assertSame([1, [['from_gross' => 'asc']]], [$lowest['size'], $lowest['sort']]);
        self::assertSame([1, [['max_gross' => 'desc']]], [$highest['size'], $highest['sort']]);
        // The brands and the parameters: one terms aggregation each, in a search of its own (S12).
        self::assertSame([0, ['field' => 'brand', 'size' => ProductSearchQuery::TERMS_SIZE]], [$brands['size'], \array_slice(self::map(self::map(self::map($brands['aggs'])['values'])['terms']), 0, 2)]);
        self::assertSame([0, ['field' => 'parameters', 'size' => ProductSearchQuery::TERMS_SIZE]], [$parameters['size'], \array_slice(self::map(self::map(self::map($parameters['aggs'])['values'])['terms']), 0, 2)]);
    }

    public function testTheFacetsOfASelectedAxisAloneAreTheSearchOfTheListingWithoutOptions(): void
    {
        $withoutOptions = $this->recording();
        $this->search($withoutOptions)->search(new ProductSearchCriteria(1, 4, facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));
        $withAnAxis = $this->recording();

        $this->search($withAnAxis)->search(new ProductSearchCriteria(1, 4, options: [EdgeCaseCatalog::KOLOR => ['czarny']], facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));

        self::assertSame(['POST /'.$this->alias().'-published/_msearch'], $withAnAxis->paths());
        [$searches] = $withAnAxis->multiSearches();
        self::assertArrayNotHasKey('aggs', $searches[0]);
        foreach (\array_slice($searches, 1) as $facets) {
            self::assertSame(0, $facets['size']);
        }
        // The same request, so the same entry of the request cache.
        self::assertContains($withoutOptions->multiSearches()[0][1], \array_slice($searches, 1));
    }

    /**
     * @return iterable<string, array{ProductSearchCriteria}>
     */
    public static function listingsWithoutAPhrase(): iterable
    {
        $categories = EdgeCaseCatalog::facetCategories(null);
        yield 'no condition' => [new ProductSearchCriteria(1, 4, facetCategoryIds: $categories)];
        yield 'a category, sorted by price' => [new ProductSearchCriteria(2, 4, categoryId: EdgeCaseCatalog::SPORT, sort: ProductSort::PriceDesc, facetCategoryIds: $categories)];
        yield 'one axis' => [new ProductSearchCriteria(1, 4, options: [EdgeCaseCatalog::KOLOR => ['czarny']], facetCategoryIds: $categories)];
        yield 'available only' => [new ProductSearchCriteria(1, 4, availableOnly: true, facetCategoryIds: $categories)];
        yield 'a price range and an axis' => [new ProductSearchCriteria(1, 4, options: [EdgeCaseCatalog::KOLOR => ['czarny']], priceMax: 20000)];
        yield 'two axes, no category facet' => [new ProductSearchCriteria(1, 4, options: [EdgeCaseCatalog::KOLOR => ['czarny'], EdgeCaseCatalog::ROZMIAR => ['M']])];
        yield 'three axes' => [new ProductSearchCriteria(1, 4, options: [EdgeCaseCatalog::KOLOR => ['czarny'], EdgeCaseCatalog::ROZMIAR => ['M'], 'Materiał' => ['wełna']])];
        yield 'a page beyond the result window' => [new ProductSearchCriteria(10_001, 1)];
    }

    /**
     * The exact total makes Elasticsearch visit every matching product to sort them; without it the page skips the
     * products that cannot be on it (spec search, "Zapytanie"). The total comes from the search of size 0 with the same
     * query, where counting costs nothing: a group of facets with the conditions of the listing, or a search that only
     * counts when no group has them.
     */
    #[DataProvider('listingsWithoutAPhrase')]
    public function testThePageDoesNotCountAndTheSearchOfSizeZeroWithItsQueryCountsTheTotal(ProductSearchCriteria $criteria): void
    {
        $http = $this->recording();

        $this->search($http)->search($criteria);

        [$searches] = $http->multiSearches();
        $page = array_shift($searches);
        self::assertNotNull($page);
        self::assertFalse($page['track_total_hits']);
        $counting = array_values(array_filter($searches, static fn (array $search): bool => true === $search['track_total_hits'] && $search['query'] === $page['query']));
        self::assertCount(1, $counting);
        self::assertSame(0, $counting[0]['size']);
    }

    /**
     * A search of size 0 (facets, counts) asks for the request cache of Elasticsearch: the same facets again (another
     * page, sort or visitor of the listing) are answered from it. The page of results does not: it differs with the
     * page and the sort, its entry is large, and the same listing again is answered by Varnish, so its entry would only
     * push the facets out of the cache.
     */
    public function testARepeatedListingTakesAllButThePageFromTheRequestCache(): void
    {
        $criteria = new ProductSearchCriteria(2, 4, facetCategoryIds: EdgeCaseCatalog::facetCategories(null));
        $first = $this->recording();
        $this->search($first)->search($criteria);
        $hits = $this->requestCacheHits();
        $http = $this->recording();

        $this->search($http)->search($criteria);

        [$headers] = $http->multiSearchHeaders();
        self::assertGreaterThan(3, \count($headers));
        self::assertFalse($headers[0]['request_cache']);
        foreach (\array_slice($headers, 1) as $header) {
            self::assertTrue($header['request_cache']);
        }
        self::assertSame(\count($headers) - 1, $this->requestCacheHits() - $hits);
    }

    /**
     * Counting the matches of a phrase on the page makes Elasticsearch score every one of them; a search of size 0
     * only filters (spec search, "Zapytanie"). So the page of a phrase neither counts nor aggregates, and the facets,
     * the price range and both counts (the phrase alone, the phrase with the variant conditions) are one search of
     * size 0.
     */
    public function testAPhraseListingIsThePageWithoutCountingAndOneFacetSearchOfSizeZero(): void
    {
        $http = $this->recording();

        $this->search($http)->search(new ProductSearchCriteria(1, 4, phrase: EdgeCaseCatalog::PHRASE, options: [EdgeCaseCatalog::KOLOR => ['czarny']], facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));

        self::assertSame(['POST /'.$this->alias().'-published/_msearch'], $http->paths());
        [$searches] = $http->multiSearches();
        [$headers] = $http->multiSearchHeaders();
        self::assertCount(2, $searches);
        [$page, $facets] = $searches;
        self::assertSame([4, false], [$page['size'], $page['track_total_hits']]);
        self::assertArrayNotHasKey('aggs', $page);
        self::assertArrayNotHasKey('post_filter', $page);
        self::assertSame([0, true], [$facets['size'], $facets['track_total_hits']]);
        self::assertArrayHasKey('aggs', $facets);
        self::assertArrayNotHasKey('post_filter', $facets);
        self::assertSame([false, true], [$headers[0]['request_cache'], $headers[1]['request_cache']]);
    }

    /**
     * The facets of a phrase do not depend on the page or the sort, so another page or sort of the phrase takes them
     * from the request cache.
     */
    public function testAnotherPageOrSortOfAPhraseTakesTheFacetsFromTheRequestCache(): void
    {
        $options = [EdgeCaseCatalog::KOLOR => ['czarny']];
        $this->search($this->recording())->search(new ProductSearchCriteria(1, 4, phrase: EdgeCaseCatalog::PHRASE, options: $options));
        $hits = $this->requestCacheHits();

        $this->search($this->recording())->search(new ProductSearchCriteria(2, 4, phrase: EdgeCaseCatalog::PHRASE, options: $options, sort: ProductSort::PriceDesc));

        self::assertSame(1, $this->requestCacheHits() - $hits);
    }

    public function testAPhraseWithExactMatchesIsNotSearchedWithTypos(): void
    {
        $http = $this->recording();

        $result = $this->search($http)->search(new ProductSearchCriteria(1, 4, phrase: EdgeCaseCatalog::PHRASE));

        self::assertGreaterThan(0, $result->total);
        self::assertSame(['POST /'.$this->alias().'-published/_msearch'], $http->paths());
        self::assertStringNotContainsString('fuzziness', json_encode($http->multiSearches(), \JSON_THROW_ON_ERROR));
    }

    /**
     * Without an exact match the listing is searched again with the typo clause, whole: the page, the facets and
     * their overflow come from the search with typos.
     */
    public function testAPhraseWithoutExactMatchesIsSearchedAgainWithTypos(): void
    {
        $http = $this->recording();
        $overflowing = $this->recording();
        $typo = substr(EdgeCaseCatalog::PHRASE, 0, -1).'q';

        $result = $this->search($http)->search(new ProductSearchCriteria(1, 4, phrase: $typo, facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));
        $counted = $this->search($overflowing, termsSize: 1)->search(new ProductSearchCriteria(1, 4, phrase: $typo, facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));

        self::assertGreaterThan(0, $result->total);
        self::assertSame(array_fill(0, 2, 'POST /'.$this->alias().'-published/_msearch'), $http->paths());
        [$exact, $typos] = $http->multiSearches();
        self::assertStringNotContainsString('fuzziness', json_encode($exact, \JSON_THROW_ON_ERROR));
        self::assertStringContainsString('fuzziness', json_encode($typos, \JSON_THROW_ON_ERROR));
        // The overflow of the facets is counted with the typos too: the exact search, then three of the typos.
        self::assertSame(array_fill(0, 4, 'POST /'.$this->alias().'-published/_msearch'), $overflowing->paths());
        foreach (\array_slice($overflowing->multiSearches(), 1) as $searches) {
            self::assertStringContainsString('fuzziness', json_encode($searches, \JSON_THROW_ON_ERROR));
        }
        self::assertEquals($result, $counted);
    }

    /**
     * @return iterable<string, array{ProductSearchCriteria}>
     */
    public static function listingsWithEveryKindOfGroup(): iterable
    {
        $categories = EdgeCaseCatalog::facetCategories(null);
        yield 'without conditions' => [new ProductSearchCriteria(1, 4, facetCategoryIds: $categories)];
        yield 'one value of the hub axis' => [new ProductSearchCriteria(1, 4, options: [EdgeCaseCatalog::HUB => ['h']], facetCategoryIds: $categories)];
        yield 'a price range' => [new ProductSearchCriteria(1, 4, priceMin: 2000, priceMax: 6000, facetCategoryIds: $categories)];
        yield 'a phrase' => [new ProductSearchCriteria(1, 4, phrase: EdgeCaseCatalog::PHRASE, facetCategoryIds: $categories)];
    }

    /**
     * Every group of the listing has more tokens than a terms aggregation of size 1 returns: the axes (with the
     * categories and the availability) and then the values of the axes are two more multi searches.
     */
    #[DataProvider('listingsWithEveryKindOfGroup')]
    public function testAGroupWithMoreTokensThanTheSizeOfTermsIsCountedByTwoMoreMultiSearches(ProductSearchCriteria $criteria): void
    {
        $exact = $this->recording();
        $overflowing = $this->recording();

        $expected = $this->search($exact)->search($criteria);
        $result = $this->search($overflowing, termsSize: 1)->search($criteria);

        self::assertSame(['POST /'.$this->alias().'-published/_msearch'], $exact->paths());
        self::assertSame(array_fill(0, 3, 'POST /'.$this->alias().'-published/_msearch'), $overflowing->paths());
        self::assertEquals($expected, $result);
    }

    /**
     * @return iterable<string, array{int, int, int, string, class-string<\Throwable>}>
     */
    public static function failedParts(): iterable
    {
        foreach (['page' => 0, 'facets' => 1, 'price' => 3] as $name => $part) {
            yield $name.', rejected' => [1, $part, 429, 'es_rejected_execution_exception', SearchUnavailable::class];
            yield $name.', unavailable' => [1, $part, 503, 'unavailable_shards_exception', SearchUnavailable::class];
            yield $name.', refused' => [1, $part, 400, 'search_phase_execution_exception', SearchIndexError::class];
        }
        yield 'axes of an overflow' => [2, 0, 429, 'es_rejected_execution_exception', SearchUnavailable::class];
        yield 'values of an overflow' => [3, 0, 500, 'illegal_state_exception', SearchIndexError::class];
    }

    /**
     * @param class-string<\Throwable> $failure
     */
    #[DataProvider('failedParts')]
    public function testAFailedPartFailsTheWholeListing(int $request, int $part, int $status, string $type, string $failure): void
    {
        $http = new RecordingSearchHttpClient(self::clientFactory()->httpClient(10.0), ['request' => $request, 'part' => $part, 'status' => $status, 'type' => $type]);

        $this->expectException($failure);

        // Without conditions: the page, the facets and two searches of the price; the size of terms makes the facets
        // overflow, so the second and the third multi search are sent.
        $this->search($http, termsSize: 1 === $request ? null : 1)->search(new ProductSearchCriteria(1, 4, facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));
    }

    /**
     * @return iterable<string, array{int, string, class-string<\Throwable>}>
     */
    public static function failedTypoSearches(): iterable
    {
        yield 'rejected' => [429, 'es_rejected_execution_exception', SearchUnavailable::class];
        yield 'refused' => [400, 'search_phase_execution_exception', SearchIndexError::class];
    }

    /**
     * The search with typos of a phrase without an exact match fails the listing like any part, never giving the empty
     * exact listing.
     *
     * @param class-string<\Throwable> $failure
     */
    #[DataProvider('failedTypoSearches')]
    public function testAFailedSearchWithTyposFailsTheWholeListing(int $status, string $type, string $failure): void
    {
        $http = new RecordingSearchHttpClient(self::clientFactory()->httpClient(10.0), ['request' => 2, 'part' => 0, 'status' => $status, 'type' => $type]);

        $this->expectException($failure);

        $this->search($http)->search(new ProductSearchCriteria(1, 4, phrase: substr(EdgeCaseCatalog::PHRASE, 0, -1).'q'));
    }

    private function requestCacheHits(): int
    {
        $response = self::esClient()->indices()->stats(['index' => $this->alias(), 'metric' => 'request_cache']);
        \assert($response instanceof Elasticsearch);
        $stats = $response->asArray()['_all'] ?? null;
        self::assertIsArray($stats);
        self::assertIsArray($stats['total'] ?? null);
        self::assertIsArray($stats['total']['request_cache'] ?? null);
        $hits = $stats['total']['request_cache']['hit_count'] ?? null;
        self::assertIsInt($hits);

        return $hits;
    }

    private function recording(): RecordingSearchHttpClient
    {
        return new RecordingSearchHttpClient(self::clientFactory()->httpClient(10.0));
    }

    /**
     * @param int|null $termsSize the size of a terms aggregation over the tokens, the default of the search without one
     */
    private function search(RecordingSearchHttpClient $http, ?int $termsSize = null): ElasticsearchProductSearch
    {
        $client = self::clientFactory()->createWith($http);

        return null === $termsSize ? new ElasticsearchProductSearch($client, $this->alias()) : new ElasticsearchProductSearch($client, $this->alias(), termsSize: $termsSize);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }
}
