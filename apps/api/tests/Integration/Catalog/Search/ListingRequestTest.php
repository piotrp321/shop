<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\ProductSort;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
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

    public function testAListingIsOneMultiSearchWithThePageAndTheSearchOfSizeZeroThatCounts(): void
    {
        $http = $this->recording();

        $this->search($http)->search(new ProductSearchCriteria(1, 4, facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));

        self::assertSame(['POST /'.$this->alias().'-published/_msearch'], $http->paths());
        [$searches] = $http->multiSearches();
        [$page, $count] = $searches;
        self::assertCount(2, $searches);
        self::assertSame(4, $page['size']);
        self::assertArrayNotHasKey('aggs', $page);
        self::assertArrayNotHasKey('post_filter', $page);
        self::assertSame([0, true], [$count['size'], $count['track_total_hits']]);
    }

    public function testTheFacetsAreOneMultiSearchOfSearchesOfSizeZeroAndThePriceRange(): void
    {
        $http = $this->recording();

        $this->search($http)->facets(new ProductSearchCriteria(1, 4, facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));

        self::assertSame(['POST /'.$this->alias().'-published/_msearch'], $http->paths());
        [$searches] = $http->multiSearches();
        // The groups of facets, then the lowest and the highest price.
        [$facets] = $searches;
        [$lowest, $highest] = \array_slice($searches, -2);
        self::assertGreaterThan(2, \count($searches));
        self::assertSame(0, $facets['size']);
        // Categories, axes, values and availability from one terms aggregation over the tokens; the brands and the
        // parameters in a search of their own, so this one stays the same body as without them.
        self::assertSame(['tokens'], array_keys(self::map($facets['aggs'])));
        // The price range without options: the lowest "from" price and the highest price of a buyable product.
        self::assertSame([1, [['from_gross' => 'asc']]], [$lowest['size'], $lowest['sort']]);
        self::assertSame([1, [['max_gross' => 'desc']]], [$highest['size'], $highest['sort']]);
    }

    public function testTheFacetsOfASelectedAxisAloneAreTheSearchOfTheListingWithoutOptions(): void
    {
        $withoutOptions = $this->recording();
        $this->search($withoutOptions)->facets(new ProductSearchCriteria(1, 4, facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));
        $withAnAxis = $this->recording();

        $this->search($withAnAxis)->facets(new ProductSearchCriteria(1, 4, options: [EdgeCaseCatalog::KOLOR => ['czarny']], facetCategoryIds: EdgeCaseCatalog::facetCategories(null)));

        self::assertSame(['POST /'.$this->alias().'-published/_msearch'], $withAnAxis->paths());
        [$searches] = $withAnAxis->multiSearches();
        foreach ($searches as $facets) {
            self::assertSame(0, $facets['size']);
        }
        // The same request, so the same entry of the request cache.
        self::assertContains($withoutOptions->multiSearches()[0][0], $searches);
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
        $this->search($first)->facets($criteria);
        $hits = $this->requestCacheHits();
        $page = $this->recording();
        $http = $this->recording();

        $this->search($page)->search($criteria);
        $this->search($http)->facets($criteria);

        [$pageHeaders] = $page->multiSearchHeaders();
        [$headers] = $http->multiSearchHeaders();
        self::assertGreaterThan(2, \count($headers));
        self::assertSame([false, true], [$pageHeaders[0]['request_cache'], $pageHeaders[1]['request_cache']]);
        foreach ($headers as $header) {
            self::assertTrue($header['request_cache']);
        }
        self::assertSame(\count($headers) + 1, $this->requestCacheHits() - $hits);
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
        $facetsHttp = $this->recording();
        $overflowing = $this->recording();
        $typo = substr(EdgeCaseCatalog::PHRASE, 0, -1).'q';
        $criteria = new ProductSearchCriteria(1, 4, phrase: $typo, facetCategoryIds: EdgeCaseCatalog::facetCategories(null));

        $result = $this->search($http)->search($criteria);
        $facets = $this->search($facetsHttp)->facets($criteria);
        $counted = $this->search($overflowing, termsSize: 1)->facets($criteria);

        self::assertGreaterThan(0, $result->total);
        self::assertSame(array_fill(0, 2, 'POST /'.$this->alias().'-published/_msearch'), $http->paths());
        [$exact, $typos] = $http->multiSearches();
        self::assertStringNotContainsString('fuzziness', json_encode($exact, \JSON_THROW_ON_ERROR));
        self::assertStringContainsString('fuzziness', json_encode($typos, \JSON_THROW_ON_ERROR));
        self::assertSame(array_fill(0, 2, 'POST /'.$this->alias().'-published/_msearch'), $facetsHttp->paths());
        // The overflow of the facets is counted with the typos too: the exact search, then the ones of the typos.
        self::assertGreaterThan(2, \count($overflowing->paths()));
        self::assertStringNotContainsString('fuzziness', json_encode($overflowing->multiSearches()[0], \JSON_THROW_ON_ERROR));
        foreach (\array_slice($overflowing->multiSearches(), 1) as $searches) {
            self::assertStringContainsString('fuzziness', json_encode($searches, \JSON_THROW_ON_ERROR));
        }
        self::assertEquals(self::withoutParameters($facets), self::withoutParameters($counted));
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

        $expected = $this->search($exact)->facets($criteria);
        $result = $this->search($overflowing, termsSize: 1)->facets($criteria);

        self::assertSame(['POST /'.$this->alias().'-published/_msearch'], $exact->paths());
        self::assertGreaterThanOrEqual(3, \count($overflowing->paths()));
        self::assertEquals(self::withoutParameters($expected), self::withoutParameters($result));
    }

    /**
     * @return iterable<string, array{bool, int, int, int, string, class-string<\Throwable>}>
     */
    public static function failedParts(): iterable
    {
        // The page: the page and the count; the facets: the only group without conditions, then two searches of the price.
        foreach ([[true, 0, 'page'], [true, 1, 'count'], [false, 0, 'facets'], [false, 1, 'lowest price'], [false, 2, 'highest price']] as [$page, $part, $name]) {
            yield $name.', rejected' => [$page, 1, $part, 429, 'es_rejected_execution_exception', SearchUnavailable::class];
            yield $name.', unavailable' => [$page, 1, $part, 503, 'unavailable_shards_exception', SearchUnavailable::class];
            yield $name.', refused' => [$page, 1, $part, 400, 'search_phase_execution_exception', SearchIndexError::class];
        }
        yield 'axes of an overflow' => [false, 2, 0, 429, 'es_rejected_execution_exception', SearchUnavailable::class];
        yield 'values of an overflow' => [false, 3, 0, 500, 'illegal_state_exception', SearchIndexError::class];
    }

    /**
     * @param class-string<\Throwable> $failure
     */
    #[DataProvider('failedParts')]
    public function testAFailedPartFailsTheWholeListing(bool $page, int $request, int $part, int $status, string $type, string $failure): void
    {
        $http = new RecordingSearchHttpClient(self::clientFactory()->httpClient(10.0), ['request' => $request, 'part' => $part, 'status' => $status, 'type' => $type]);

        $this->expectException($failure);

        // Without conditions the facets are the search of one group and two searches of the price; the size of terms
        // makes them overflow, so the second and the third multi search are sent.
        $search = $this->search($http, termsSize: 1 === $request ? null : 1);
        $criteria = new ProductSearchCriteria(1, 4, facetCategoryIds: EdgeCaseCatalog::facetCategories(null));
        $page ? $search->search($criteria) : $search->facets($criteria);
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

    /**
     * The ranking of the parameters without selection is approximate past the size of terms (spec search-completeness,
     * "Ryzyka"), and {@see ListingEquivalenceTest} checks them there; these tests are about the searches of the axes.
     */
    private static function withoutParameters(SearchFacets $facets): SearchFacets
    {
        return new SearchFacets($facets->categoryCounts, $facets->options, $facets->price, $facets->availableCount, $facets->brands);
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
