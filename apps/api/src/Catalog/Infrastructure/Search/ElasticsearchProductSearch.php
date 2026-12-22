<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\OptionFacet;
use App\Catalog\Application\Search\OptionValue;
use App\Catalog\Application\Search\PriceRange;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\ProductSuggestion;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchResult;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Product\ProductStatus;
use Elastic\Elasticsearch\Client;

/**
 * The page of a listing is one search and its facets one `_msearch` ({@see ProductSearchQuery}), two requests made in
 * parallel by the store; a group of facets with more tokens than the size of terms takes more searches, and a phrase
 * that matches nothing exactly is searched again with typos. An error of any part is the error of the whole request
 * (503 for a transient one, 500 otherwise), never facets with some groups missing.
 *
 * Reads only through the published alias of the alias, only with searches: its filter (`status: published`) is applied by
 * Elasticsearch to every search, while a read by id (GET, mget) would bypass it (docs/features/admin-queries/spec.md, D13).
 */
final readonly class ElasticsearchProductSearch implements ProductSearch
{
    /**
     * @param string $alias           the alias of the product index; the searches go to its published alias
     * @param int    $maxResultWindow the index.max_result_window of the index (Elasticsearch's default is 10 000)
     * @param int    $termsSize       the size of a terms aggregation over the tokens ({@see ProductSearchQuery::TERMS_SIZE})
     */
    public function __construct(
        private Client $client,
        private string $alias,
        private int $maxResultWindow = 10_000,
        private int $termsSize = ProductSearchQuery::TERMS_SIZE,
    ) {
    }

    /**
     * A phrase is matched exactly first; only when it matches no product exactly (in the category, whatever the other
     * conditions) is the page searched again, whole (the page and the total), with typos (spec search, "Zapytanie").
     * The conditions do not switch to typos, so the count at a value of a facet stays the total after choosing it. The
     * typo search of a frequent word matches nearly the products of the exact one and costs a large part of the
     * search, so it is paid only when needed.
     */
    public function search(ProductSearchCriteria $criteria): SearchResult
    {
        return $this->page($criteria, typos: false) ?? $this->page($criteria, typos: true) ?? throw new \LogicException('A search with typos always gives a page.');
    }

    /**
     * The facets of the same listing as {@see search()}, by the same rule for typos, so both describe one set of
     * products (docs/features/search-completeness/spec.md, D1).
     */
    public function facets(ProductSearchCriteria $criteria): SearchFacets
    {
        return $this->facetsOf($criteria, typos: false) ?? $this->facetsOf($criteria, typos: true) ?? throw new \LogicException('A search with typos always gives facets.');
    }

    public function suggest(string $phrase, int $limit): array
    {
        // Scored like the relevance of a listing: with the statistics of the words in the whole index (M3).
        return array_map(self::suggestion(...), $this->hitsOf($this->searchOne(SearchStatsGroup::StoreSuggestions, [
            'query' => ['bool' => [
                'filter' => [self::published()],
                // Every word, the last one as the beginning of a word: the prefixes of `suggest` (ES-INDEX, variant P1).
                'must' => [['match_bool_prefix' => [ProductIndexDefinition::SUGGEST_FIELD => ['query' => $phrase, 'operator' => 'and']]]],
            ]],
            'size' => $limit,
            'track_total_hits' => false,
            '_source' => ['id', 'public_id', 'name', 'brand', 'main_image'],
            'sort' => self::byScore(),
        ], ProductSearchQuery::GLOBAL_SCORES)));
    }

    /**
     * @param array<string, mixed> $hit
     *
     * @throws SearchIndexError when the _source does not have the fields of a suggestion
     */
    private static function suggestion(array $hit): ProductSuggestion
    {
        $source = self::map($hit['_source'] ?? null);
        if (!\is_string($source['id'] ?? null) || !\is_int($source['public_id'] ?? null) || !\is_string($source['name'] ?? null)) {
            throw new SearchIndexError('A suggested document does not match the index definition.');
        }
        $brand = $source['brand'] ?? null;
        $image = $source['main_image'] ?? null;

        return new ProductSuggestion(
            $source['id'],
            $source['public_id'],
            $source['name'],
            \is_string($brand) ? $brand : null,
            \is_array($image) && \is_string($image['key'] ?? null) && \is_string($image['alt'] ?? null) ? ['key' => $image['key'], 'alt' => $image['alt']] : null,
        );
    }

    public function similar(string $productId, int $limit): array
    {
        // The product itself, through the published alias like every read of the store: its brand, its category, its
        // price and its tokens of `attrs` (kept out of the _source, read from the doc values).
        $hits = $this->hitsOf($this->searchOne(SearchStatsGroup::StoreSimilar, [
            'query' => ['bool' => ['filter' => [self::published(), ['ids' => ['values' => [$productId]]]]]],
            'size' => 1,
            'track_total_hits' => false,
            '_source' => ['brand', 'main_category_id', 'from_gross'],
            'docvalue_fields' => ['attrs'],
        ]));
        if ([] === $hits) {
            return [];
        }
        $source = self::map($hits[0]['_source'] ?? null);
        $price = $source['from_gross'] ?? null;
        $category = $source['main_category_id'] ?? null;
        if (!\is_int($price) || !\is_string($category)) {
            return [];
        }
        $attributes = self::map($hits[0]['fields'] ?? [])['attrs'] ?? [];

        // Every shared feature adds the same score, the brand more than all parameters together (D6).
        $should = [];
        if (\is_string($source['brand'] ?? null)) {
            $should[] = ['constant_score' => ['filter' => ['term' => ['brand' => $source['brand']]], 'boost' => 100]];
        }
        foreach (\is_array($attributes) ? $attributes : [] as $token) {
            $should[] = ['constant_score' => ['filter' => ['term' => ['attrs' => self::string($token)]], 'boost' => 1]];
        }

        return $this->documents($this->searchOne(SearchStatsGroup::StoreSimilar, [
            'query' => ['bool' => [
                'filter' => [
                    self::published(),
                    ['term' => ['purchasable' => true]],
                    ['term' => ['main_category_id' => $category]],
                    ['range' => ['from_gross' => ['gte' => intdiv($price, 2), 'lte' => $price * 2]]],
                ],
                'must_not' => [['ids' => ['values' => [$productId]]]],
                'should' => $should,
            ]],
            'size' => $limit,
            'track_total_hits' => false,
            'sort' => self::byScore(),
        ]));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     *
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    private function searchOne(SearchStatsGroup $group, array $body, ?string $searchType = null): array
    {
        $params = ['index' => ElasticsearchSearchIndexMaintenance::publishedAliasOf($this->alias), 'allow_partial_search_results' => false, 'body' => $group->on($body)];
        if (null !== $searchType) {
            $params['search_type'] = $searchType;
        }

        return self::map(ElasticsearchErrorClassifier::whole('search', ElasticsearchErrorClassifier::request('search', fn () => $this->client->search($params))->asArray()));
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return list<array<string, mixed>>
     */
    private function hitsOf(array $response): array
    {
        $hits = self::map($response['hits'] ?? null)['hits'] ?? null;
        if (!\is_array($hits) || !array_is_list($hits)) {
            throw new SearchIndexError('Elasticsearch returned a search response without hits.');
        }

        return array_map(self::map(...), $hits);
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return list<ProductDocument>
     */
    private function documents(array $response): array
    {
        return array_map(static fn (array $hit): ProductDocument => ProductIndexDefinition::document($hit['_source'] ?? null), $this->hitsOf($response));
    }

    /**
     * @return array<string, mixed>
     */
    private static function published(): array
    {
        return ['term' => ['status' => ProductStatus::Published->value]];
    }

    /**
     * Best first, ties by the id (as the listing sort).
     *
     * @return list<array<string, mixed>>
     */
    private static function byScore(): array
    {
        return [['_score' => 'desc'], ['id_hi' => ['order' => 'asc', 'unmapped_type' => 'long']], ['id_lo' => ['order' => 'asc', 'unmapped_type' => 'long']]];
    }

    /**
     * @return SearchResult|null null when the phrase matches no product exactly
     */
    private function page(ProductSearchCriteria $criteria, bool $typos): ?SearchResult
    {
        // Elasticsearch rejects from + size beyond the result window. A page starting at or after its end only
        // counts the matches; a page crossing it is cut at its end.
        $from = ($criteria->page - 1) * $criteria->perPage;
        [$from, $size] = $from >= $this->maxResultWindow ? [0, 0] : [$from, min($criteria->perPage, $this->maxResultWindow - $from)];

        $query = new ProductSearchQuery($criteria, $this->termsSize, $typos);
        $total = null;
        if ($criteria->count) {
            $responses = $this->multiSearch(SearchStatsGroup::StorePage, $query->pageSearches($from, $size));
            $total = self::total($responses[1]);
            if (null !== $criteria->phrase) {
                // The hits count the products the phrase matches in the category, before the other conditions.
                if (!$typos && 0 === $total) {
                    return null;
                }
                $total = self::totalOfPhrase($responses[1], $total);
            }
        } else {
            $responses = $this->multiSearch(SearchStatsGroup::StorePage, $query->pageOnly($from, $size));
        }

        $hits = self::map($responses[0]['hits'] ?? null);
        if (!\is_array($hits['hits'] ?? null)) {
            throw new SearchIndexError('Elasticsearch returned a search response without hits.');
        }
        // Without the count a page with hits proves that the phrase matches in the category; an empty one may be a
        // phrase that matches nothing exactly (the facets then search with typos) or a page past the end, which the
        // search of the matches tells apart.
        if (!$criteria->count && null !== $criteria->phrase && !$typos && [] === $hits['hits'] && 0 === self::total($this->multiSearch(SearchStatsGroup::StoreCount, $query->countSearches())[0])) {
            return null;
        }
        $items = [];
        foreach ($hits['hits'] as $hit) {
            $items[] = ProductIndexDefinition::document(\is_array($hit) ? ($hit['_source'] ?? null) : null);
        }

        return new SearchResult($items, $total, null === $total ? null : min($total, $this->maxResultWindow));
    }

    /**
     * @return SearchFacets|null null when the phrase matches no product exactly
     */
    private function facetsOf(ProductSearchCriteria $criteria, bool $typos): ?SearchFacets
    {
        $query = new ProductSearchQuery($criteria, $this->termsSize, $typos);
        $responses = $this->multiSearch(SearchStatsGroup::StoreFacets, $query->facetSearches());

        if ($query->facetsInOneSearch()) {
            $facets = $responses[0];
            // The products the phrase matches in the category, before the other conditions.
            $matched = self::total($facets);
            if (!$typos && 0 === $matched) {
                return null;
            }
            $totalGroup = $query->totalGroup();
            $total = null === $totalGroup ? self::totalOfPhrase($facets, $matched) : self::groupOfOneSearch($facets, $totalGroup)[1];
        } else {
            $facets = null;
            $total = self::totalOfGroups($query, $responses) ?? throw new SearchIndexError('Elasticsearch returned no response of the search counting the total.');
        }

        $facts = [];
        foreach ($query->groups as $index => $group) {
            [$aggregations, $count] = null !== $facets
                ? self::groupOfOneSearch($facets, $index)
                // A group that only counts its products has no aggregations.
                : [isset($responses[$index]['aggregations']) ? self::aggregationsOf($responses[$index]) : [], $group->count ? self::total($responses[$index]) : null];
            $facts[$index] = self::firstFacts($group, $criteria, $aggregations, $count);
        }
        $this->countOverflows($query, $criteria, $facts);
        $this->countParameterOverflows($query, $criteria, $facts);

        $prices = null;
        if ($query->priceOfProducts) {
            $prices = null !== $facets
                ? self::priceOfAggregation(self::map(self::aggregationsOf($facets)['prices'] ?? null))
                : self::priceOfTopHits($responses[\count($query->groups)], $responses[1 + \count($query->groups)]);
        }

        return self::assemble($query, $criteria, $total, $facts, $prices, $this->maxResultWindow);
    }

    /**
     * The total of a listing with a phrase: the aggregation {@see ProductSearchQuery::TOTAL} of the counting search when
     * there are conditions beside the category and the phrase, else the products the phrase matches.
     *
     * @param array<string, mixed> $response
     */
    private static function totalOfPhrase(array $response, int $matched): int
    {
        $aggregations = isset($response['aggregations']) ? self::aggregationsOf($response) : [];

        return isset($aggregations[ProductSearchQuery::TOTAL]) ? self::int(self::map($aggregations[ProductSearchQuery::TOTAL])['doc_count'] ?? null) : $matched;
    }

    /**
     * The values of the ten parameters without selection with most products, counted again in a group whose terms
     * aggregation over `attrs` left tokens out. The parameters are chosen by the tokens that aggregation returned, so
     * the choice and the order are then only near the true ones (docs/features/search-completeness/spec.md, "Ryzyka").
     * Only the names counted again stay: another name has the values of the cut aggregation, which may be incomplete,
     * and a name counted again to its thirty values could fall behind it.
     *
     * @param array<int, array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool, brands: array<string, int>, attributes: array<string, array<string, int>>, attributesCut: bool, parameter: array<string, int>}> $facts
     */
    private function countParameterOverflows(ProductSearchQuery $query, ProductSearchCriteria $criteria, array &$facts): void
    {
        foreach ($query->groups as $index => $group) {
            if (!$group->parameters || !$facts[$index]['attributesCut']) {
                continue;
            }
            $names = \array_slice(array_keys(self::parameterCounts($facts[$index]['attributes'], $criteria)), 0, ProductSearchQuery::MAX_AXES);
            if ([] === $names) {
                continue;
            }
            $names = array_map(strval(...), $names);
            $responses = $this->multiSearch(SearchStatsGroup::StoreFacets, self::withoutHeaders($query->parameterSearches($index, $names)));
            $aggregations = $query->facetsInOneSearch() ? self::groupOfOneSearch($responses[0], $index)[0] : self::aggregationsOf($responses[0]);
            $counted = [];
            foreach ($names as $position => $name) {
                $values = [];
                foreach (self::buckets($aggregations['values_'.$position] ?? null) as $bucket) {
                    $values[ProductFacetTokens::readAttribute(self::string($bucket['key'] ?? null))[1]] = self::int($bucket['doc_count'] ?? null);
                }
                $counted[$name] = $values;
            }
            $facts[$index]['attributes'] = $counted;
        }
    }

    /**
     * The products per parameter without selection, most first, then by name: the sum of its values, as a product has
     * one value of a parameter.
     *
     * @param array<string, array<string, int>> $attributes
     *
     * @return array<string, int>
     */
    private static function parameterCounts(array $attributes, ProductSearchCriteria $criteria): array
    {
        $counts = [];
        foreach ($attributes as $name => $values) {
            $name = (string) $name;
            // A name with a colon could not be sent back as a filter (`<name>:<value>`, split on the first colon);
            // the panel refuses one, the seed never has one.
            if (!isset($criteria->parameters[$name]) && !str_contains($name, ':')) {
                $counts[$name] = array_sum($values);
            }
        }
        uksort($counts, static fn (string $a, string $b): int => $counts[$b] <=> $counts[$a] ?: strcmp($a, $b));

        return $counts;
    }

    /**
     * The groups with more tokens than the size of terms, counted again: first the axes (with the categories, the
     * availability and the selected values), then the values of the axes found.
     *
     * @param array<int, array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool, brands: array<string, int>, attributes: array<string, array<string, int>>, attributesCut: bool, parameter: array<string, int>}> $facts
     */
    private function countOverflows(ProductSearchQuery $query, ProductSearchCriteria $criteria, array &$facts): void
    {
        $overflowing = array_keys(array_filter($facts, static fn (array $one): bool => $one['overflow']));
        if ([] === $overflowing) {
            return;
        }

        $responses = $this->multiSearch(SearchStatsGroup::StoreFacets, self::withoutHeaders($query->axesSearches($overflowing)));
        $axes = [];
        foreach ($overflowing as $position => $index) {
            $aggregations = $query->facetsInOneSearch() ? self::groupOfOneSearch($responses[0], $index)[0] : self::aggregationsOf($responses[$position]);
            $facts[$index] = self::axesFacts($query->groups[$index], $criteria, $aggregations, $facts[$index]);
            if ($query->groups[$index]->freeAxes && [] !== $facts[$index]['axes']) {
                $axes[$index] = array_map(strval(...), array_keys($facts[$index]['axes']));
            }
        }
        if ([] === $axes) {
            return;
        }

        $responses = $this->multiSearch(SearchStatsGroup::StoreFacets, self::withoutHeaders($query->valuesSearches($axes)));
        $position = 0;
        foreach ($axes as $index => $names) {
            $aggregations = $query->facetsInOneSearch() ? self::groupOfOneSearch($responses[0], $index)[0] : self::aggregationsOf($responses[$position]);
            $aggregations = FacetGroup::NESTED === $query->groups[$index]->kind ? self::matching($aggregations) : $aggregations;
            $one = $facts[$index];
            foreach ($names as $axisPosition => $axis) {
                $values = [];
                foreach (self::buckets($aggregations['values_'.$axisPosition] ?? null) as $bucket) {
                    $values[self::optionValue($query->groups[$index], self::string($bucket['key'] ?? null))] = self::bucketCount($query->groups[$index], $bucket);
                }
                $one['values'][$axis] = $values;
            }
            $facts[$index] = $one;
            ++$position;
        }
    }

    /**
     * @param list<array{array<string, mixed>, array<string, mixed>}> $searches the header line and the body of every search
     *
     * @return list<array<string, mixed>> the response of every search, in order
     *
     * @throws SearchUnavailable when Elasticsearch or a part of the search failed transiently
     * @throws SearchIndexError  when a part of the search failed for good
     */
    private function multiSearch(SearchStatsGroup $group, array $searches): array
    {
        $body = [];
        foreach ($searches as [$header, $search]) {
            // Every search asks for the request cache (M6) unless its header says otherwise: the facets of the same
            // listing again are answered from it until the next refresh, a page of results is not cached (its entry is
            // large and seldom repeated before Varnish answers it).
            $body[] = $header + ['request_cache' => true, 'allow_partial_search_results' => false];
            $body[] = $group->on($search);
        }
        $response = ElasticsearchErrorClassifier::request('search', fn () => $this->client->msearch(['index' => ElasticsearchSearchIndexMaintenance::publishedAliasOf($this->alias), 'body' => $body]))->asArray();
        $parts = $response['responses'] ?? null;
        if (!\is_array($parts) || !array_is_list($parts) || \count($parts) !== \count($searches)) {
            throw new SearchIndexError('Elasticsearch returned a multi search response without a response for every search.');
        }

        $responses = [];
        foreach ($parts as $part) {
            $part = self::map($part);
            if (isset($part['error'])) {
                $status = \is_int($part['status'] ?? null) ? $part['status'] : 500;
                $message = \sprintf('Elasticsearch rejected a part of the search: %d %s', $status, ElasticsearchErrorClassifier::describe($part['error']));

                throw ElasticsearchErrorClassifier::isTransient($status, ElasticsearchErrorClassifier::errorType($part['error'])) ? new SearchUnavailable($message) : new SearchIndexError($message);
            }
            $responses[] = self::map(ElasticsearchErrorClassifier::whole('search', $part));
        }

        return $responses;
    }

    /**
     * @param list<array<string, mixed>> $searches
     *
     * @return list<array{array<string, mixed>, array<string, mixed>}> every search with an empty header line
     */
    private static function withoutHeaders(array $searches): array
    {
        return array_map(static fn (array $search): array => [[], $search], $searches);
    }

    /**
     * What a group counted in the first multi search.
     *
     * @param array<string, mixed> $aggregations
     *
     * @return array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool, brands: array<string, int>, attributes: array<string, array<string, int>>, attributesCut: bool, parameter: array<string, int>}
     */
    private static function firstFacts(FacetGroup $group, ProductSearchCriteria $criteria, array $aggregations, ?int $count): array
    {
        $facts = ['axes' => [], 'values' => [], 'categories' => [], 'available' => 0, 'count' => $count, 'price' => null, 'overflow' => false, 'brands' => [], 'attributes' => [], 'attributesCut' => false, 'parameter' => []];
        foreach (['brands', 'chosen_brands'] as $name) {
            if (isset($aggregations[$name])) {
                foreach (self::buckets($aggregations[$name]) as $bucket) {
                    $facts['brands'][self::string($bucket['key'] ?? null)] = self::int($bucket['doc_count'] ?? null);
                }
            }
        }
        if (isset($aggregations['attrs'])) {
            $attributes = self::map($aggregations['attrs']);
            $facts['attributesCut'] = self::isCut($attributes);
            foreach (self::buckets($attributes) as $bucket) {
                [$name, $value] = ProductFacetTokens::readAttribute(self::string($bucket['key'] ?? null));
                $facts['attributes'][$name][$value] = self::int($bucket['doc_count'] ?? null);
            }
        }
        foreach (['parameter', 'chosen_parameter'] as $name) {
            if (isset($aggregations[$name])) {
                foreach (self::buckets($aggregations[$name]) as $bucket) {
                    $facts['parameter'][ProductFacetTokens::readAttribute(self::string($bucket['key'] ?? null))[1]] = self::int($bucket['doc_count'] ?? null);
                }
            }
        }

        if (FacetGroup::TOKENS === $group->kind) {
            if (!$group->countsTokens()) {
                return $facts;
            }
            $tokens = self::map($aggregations['tokens'] ?? null);
            $facts['overflow'] = self::isCut($tokens);
            foreach (self::buckets($tokens) as $bucket) {
                self::addToken($facts, self::readKey($group, self::string($bucket['key'] ?? null)), self::int($bucket['doc_count'] ?? null), $criteria);
            }

            return $facts;
        }

        if (isset($aggregations['pairs'])) {
            $pairs = self::map($aggregations['pairs']);
            $facts['overflow'] = self::isCut($pairs);
            foreach (self::buckets($pairs) as $bucket) {
                self::addToken($facts, self::readKey($group, self::string($bucket['key'] ?? null)), self::int($bucket['doc_count'] ?? null), $criteria);
            }
        }
        if (isset($aggregations['partial'])) {
            self::addPriceRange($facts, $group, $criteria, $aggregations);
        }
        if (isset($aggregations['variants'])) {
            $matching = self::matching($aggregations);
            if (isset($matching['axes'])) {
                $facts['overflow'] = self::isCut(self::map($matching['axes']));
                foreach (self::buckets($matching['axes']) as $bucket) {
                    $facts['axes'][self::string($bucket['key'] ?? null)] = self::productCount($bucket);
                }
            }
            if (isset($matching['options'])) {
                $facts['overflow'] = $facts['overflow'] || self::isCut(self::map($matching['options']));
                foreach (self::buckets($matching['options']) as $bucket) {
                    self::addToken($facts, self::readKey($group, self::string($bucket['key'] ?? null)), self::productCount($bucket), $criteria);
                }
            }
            if ($group->price) {
                $facts['price'] = self::priceOfAggregation($matching);
            }
        }
        if (isset($aggregations['categories'])) {
            foreach (self::map(self::map($aggregations['categories'])['buckets'] ?? null) as $categoryId => $bucket) {
                $facts['categories'][(string) $categoryId] = self::int(self::map($bucket)['doc_count'] ?? null);
            }
        }

        return $facts;
    }

    /**
     * Reads a group that counts the axes and the values in a price range from the tokens ({@see ProductSearchQuery}):
     * the tokens of every product of the group, less the options of the products with a buyable price outside the
     * range, plus the options of their variants in the range.
     *
     * @param array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool, brands: array<string, int>, attributes: array<string, array<string, int>>, attributesCut: bool, parameter: array<string, int>} $facts
     * @param array<string, mixed>                                                                                                                                                                                                                                                                                                    $aggregations
     */
    private static function addPriceRange(array &$facts, FacetGroup $group, ProductSearchCriteria $criteria, array $aggregations): void
    {
        $tokens = self::map($aggregations['tokens'] ?? null);
        $partial = self::map($aggregations['partial']);
        $partialTokens = self::map($partial['tokens'] ?? null);
        $partialOptions = self::map(self::matching($partial)['options'] ?? null);
        $facts['overflow'] = self::isCut($tokens) || self::isCut($partialTokens) || self::isCut($partialOptions);

        foreach (self::buckets($tokens) as $bucket) {
            self::addToken($facts, self::readKey($group, self::string($bucket['key'] ?? null)), self::int($bucket['doc_count'] ?? null), $criteria);
        }
        // The tokens of the partial products come off, their options in the range (counted by products) go on.
        foreach ([[$partialTokens, -1, false], [$partialOptions, 1, true]] as [$buckets, $sign, $nested]) {
            foreach (self::buckets($buckets) as $bucket) {
                [$kind, $axis, $value] = self::readKey($group, self::string($bucket['key'] ?? null));
                if (ProductFacetTokens::READ_OPTION !== $kind) {
                    throw new SearchIndexError('Elasticsearch returned an option bucket that is not an option.');
                }
                $facts['values'][$axis][$value] = ($facts['values'][$axis][$value] ?? 0) + $sign * ($nested ? self::productCount($bucket) : self::int($bucket['doc_count'] ?? null));
            }
        }
        // A value left with no product is no value; the order of the values is the assembler's.
        foreach ($facts['values'] as $axis => $values) {
            $facts['values'][$axis] = array_filter($values, static fn (int $count): bool => $count > 0);
            if ([] === $facts['values'][$axis]) {
                unset($facts['values'][$axis]);
            }
        }
    }

    /**
     * What an overflowing group counted in the second multi search: the ten axes, the categories and the availability
     * of the tokens, and the values of the selected axes; the values of the axes come with the third one.
     *
     * @param array<string, mixed>                                                                                                                                                                                                                                                                                                    $aggregations
     * @param array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool, brands: array<string, int>, attributes: array<string, array<string, int>>, attributesCut: bool, parameter: array<string, int>} $facts
     *
     * @return array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool, brands: array<string, int>, attributes: array<string, array<string, int>>, attributesCut: bool, parameter: array<string, int>}
     */
    private static function axesFacts(FacetGroup $group, ProductSearchCriteria $criteria, array $aggregations, array $facts): array
    {
        $aggregations = FacetGroup::NESTED === $group->kind ? self::matching($aggregations) : $aggregations;
        $facts['axes'] = [];
        $facts['values'] = [];
        if ($group->freeAxes) {
            foreach (self::buckets($aggregations['axes'] ?? null) as $bucket) {
                $key = self::string($bucket['key'] ?? null);
                $facts['axes'][self::axisOf($group, $key)] = self::bucketCount($group, $bucket);
            }
        }
        if (FacetGroup::TOKENS === $group->kind) {
            if ($group->categories) {
                $facts['categories'] = [];
                foreach (self::buckets($aggregations['categories'] ?? null) as $bucket) {
                    self::addToken($facts, self::readKey($group, self::string($bucket['key'] ?? null)), self::int($bucket['doc_count'] ?? null), $criteria);
                }
            }
            if ($group->availability) {
                $facts['available'] = 0;
                foreach (self::buckets($aggregations['available'] ?? null) as $bucket) {
                    $facts['available'] = self::int($bucket['doc_count'] ?? null);
                }
            }
        }
        foreach ($group->selected as $position => [$axis]) {
            foreach (['top_', 'chosen_'] as $name) {
                foreach (self::buckets($aggregations[$name.$position] ?? null) as $bucket) {
                    $facts['values'][$axis][self::optionValue($group, self::string($bucket['key'] ?? null))] = self::bucketCount($group, $bucket);
                }
            }
        }

        return $facts;
    }

    /**
     * Counts one token read from a bucket: an option, a category of the facet, an axis or the availability.
     *
     * @param array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool, brands: array<string, int>, attributes: array<string, array<string, int>>, attributesCut: bool, parameter: array<string, int>} $facts
     * @param array{string, string, string}                                                                                                                                                                                                                                                                                           $token the token as {@see ProductFacetTokens::read()} gives it
     */
    private static function addToken(array &$facts, array $token, int $count, ProductSearchCriteria $criteria): void
    {
        [$kind, $first, $second] = $token;
        if (ProductFacetTokens::READ_OPTION === $kind) {
            $facts['values'][$first][$second] = $count;
        } elseif (ProductFacetTokens::READ_AXIS === $kind) {
            $facts['axes'][$first] = $count;
        } elseif (ProductFacetTokens::READ_CATEGORY === $kind && \in_array($first, $criteria->facetCategoryIds, true)) {
            $facts['categories'][$first] = $count;
        } elseif (ProductFacetTokens::READ_PURCHASABLE === $kind) {
            $facts['available'] = $count;
        }
    }

    /**
     * Reads the key of a bucket of the tokens of a group: a token of `facets` or `buy_facets`, the partner of the
     * option of a group of pairs, or the plain axis or option of a nested variant.
     *
     * @return array{string, string, string}
     */
    private static function readKey(FacetGroup $group, string $key): array
    {
        if (FacetGroup::PAIRS === $group->kind) {
            [$axis, [$value]] = $group->options[0];

            return ProductFacetTokens::readPairPartner($key, $axis, $value);
        }

        return ProductFacetTokens::read($key);
    }

    /**
     * The axis of an axis bucket of a group of the second multi search: the name itself in a nested group.
     */
    private static function axisOf(FacetGroup $group, string $key): string
    {
        if (FacetGroup::NESTED === $group->kind) {
            return $key;
        }
        [$kind, $axis] = self::readKey($group, $key);

        return ProductFacetTokens::READ_AXIS === $kind ? $axis : throw new SearchIndexError('Elasticsearch returned an axis bucket that is not an axis.');
    }

    /**
     * The value of an option bucket of a group.
     */
    private static function optionValue(FacetGroup $group, string $key): string
    {
        [$kind, , $value] = self::readKey($group, $key);

        return ProductFacetTokens::READ_OPTION === $kind ? $value : throw new SearchIndexError('Elasticsearch returned an option bucket that is not an option.');
    }

    /**
     * The products of a bucket: the bucket itself for a token (once in a product), its reverse_nested count for a variant.
     *
     * @param array<string, mixed> $bucket
     */
    private static function bucketCount(FacetGroup $group, array $bucket): int
    {
        return FacetGroup::NESTED === $group->kind ? self::productCount($bucket) : self::int($bucket['doc_count'] ?? null);
    }

    /**
     * Whether a terms aggregation left buckets out.
     *
     * @param array<string, mixed> $terms
     */
    private static function isCut(array $terms): bool
    {
        return self::int($terms['sum_other_doc_count'] ?? null) > 0;
    }

    /**
     * The aggregations and the count of a group of a listing with a phrase (an aggregation of the search of the facets
     * or of an overflow).
     *
     * @param array<string, mixed> $response
     *
     * @return array{array<string, mixed>, int}
     */
    private static function groupOfOneSearch(array $response, int $index): array
    {
        $group = self::map(self::aggregationsOf($response)[ProductSearchQuery::groupName($index)] ?? null);

        return [$group, self::int($group['doc_count'] ?? null)];
    }

    /**
     * @param array<int, array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool, brands: array<string, int>, attributes: array<string, array<string, int>>, attributesCut: bool, parameter: array<string, int>}> $facts
     * @param array{int, int}|null                                                                                                                                                                                                                                                                                                                $prices the price range of the buyable products, without options
     */
    private static function assemble(ProductSearchQuery $query, ProductSearchCriteria $criteria, int $total, array $facts, ?array $prices, int $window): SearchFacets
    {
        $buyable = $criteria->availableOnly || null !== $criteria->priceMin || null !== $criteria->priceMax;
        $categories = [];
        $available = $buyable ? $total : 0;
        $price = $prices;
        $freeAxes = [];
        $freeValues = [];
        $selectedValues = [];
        $brands = [];
        $attributes = [];
        $selectedParameters = [];
        foreach ($query->groups as $index => $group) {
            $one = $facts[$index];
            if ($group->brands) {
                $brands = $one['brands'];
            }
            if ($group->parameters) {
                $attributes = $one['attributes'];
            }
            if (null !== $group->withoutParameter) {
                $selectedParameters[$group->withoutParameter] = $one['parameter'];
            }
            if ($group->categories) {
                $categories = array_filter($one['categories'], static fn (int $count): bool => $count > 0);
            }
            if ($group->freeAxes) {
                [$freeAxes, $freeValues] = [$one['axes'], $one['values']];
            }
            if (!$buyable && $group->availability) {
                $available = $one['available'];
            }
            if (!$buyable && $group->count) {
                $available = $one['count'] ?? 0;
            }
            if ($group->price) {
                $price = $one['price'];
            }
            foreach ($group->selected as [$axis]) {
                $selectedValues[$axis] = $one['values'][$axis] ?? [];
            }
        }
        // The order of the buckets of a terms aggregation: most products first, then by key.
        uksort($categories, static fn (string $a, string $b): int => $categories[$b] <=> $categories[$a] ?: strcmp($a, $b));

        $selectedAxes = [];
        foreach ($criteria->options as $axis => $values) {
            $selectedAxes[(string) $axis] = $values;
        }
        $parameters = [];
        foreach (ProductSearchQuery::parameters($criteria) as [$name, $values]) {
            $parameters[$name] = $values;
        }

        return new SearchFacets(
            $categories,
            self::options($selectedAxes, $total, $freeAxes, $freeValues, $selectedValues),
            null === $price ? null : new PriceRange($price[0], $price[1]),
            $available,
            self::brands($criteria->brands, $brands),
            self::options($parameters, $total, self::parameterCounts($attributes, $criteria), $attributes, $selectedParameters),
            $total,
            min($total, $window),
        );
    }

    /**
     * The twenty brands with most products, then by name, and every selected brand, also with 0 and beyond the
     * twentieth (after the kept ones).
     *
     * @param list<string>       $selected
     * @param array<string, int> $counts   brand => products
     *
     * @return list<OptionValue>
     */
    private static function brands(array $selected, array $counts): array
    {
        $list = [];
        foreach ($counts as $brand => $count) {
            $list[(string) $brand] = $count;
        }
        foreach ($selected as $brand) {
            $list[$brand] ??= 0;
        }
        $values = [];
        foreach ($list as $brand => $count) {
            $values[] = new OptionValue((string) $brand, $count);
        }
        usort($values, static fn (OptionValue $a, OptionValue $b): int => $b->count <=> $a->count ?: strcmp($a->value, $b->value));
        $kept = \array_slice($values, 0, ProductSearchQuery::MAX_BRANDS);
        foreach (\array_slice($values, ProductSearchQuery::MAX_BRANDS) as $value) {
            if (\in_array($value->value, $selected, true)) {
                $kept[] = $value;
            }
        }

        return $kept;
    }

    /**
     * The ten axes without selection with most products, each with its thirty values with most products, and every
     * selected axis (with all `total` products) with its values without its own condition, the selected values always
     * listed, also with 0 and beyond the thirtieth. Axes by products, then by name; values by products, then by value.
     * The filterable parameters are ranked the same way, a parameter in place of an axis.
     *
     * @param array<string, list<string>>       $selected       selected axis => its selected values
     * @param array<string, int>                $freeAxes       axis => products
     * @param array<string, array<string, int>> $freeValues     axis => value => products
     * @param array<string, array<string, int>> $selectedValues selected axis => value => products, without its own condition
     *
     * @return list<OptionFacet>
     */
    private static function options(array $selected, int $total, array $freeAxes, array $freeValues, array $selectedValues): array
    {
        /** @var array<string, array{int, array<string, int>}> $axes */
        $axes = [];
        foreach ($freeAxes as $axis => $count) {
            $axis = (string) $axis;
            $values = $freeValues[$axis] ?? [];
            // An axis without values (cut off before them) is not listed.
            if (!isset($selected[$axis]) && [] !== $values) {
                $axes[$axis] = [$count, $values];
            }
        }
        $free = array_map(strval(...), array_keys($axes));
        usort($free, static fn (string $a, string $b): int => $axes[$b][0] <=> $axes[$a][0] ?: strcmp($a, $b));
        $axes = array_intersect_key($axes, array_flip(\array_slice($free, 0, ProductSearchQuery::MAX_AXES)));
        foreach ($selected as $axis => $values) {
            $counts = $selectedValues[$axis] ?? [];
            // A selected value without products stays in the list with 0.
            foreach ($values as $value) {
                $counts[$value] ??= 0;
            }
            $axes[$axis] = [$total, $counts];
        }

        $order = array_map(strval(...), array_keys($axes));
        usort($order, static fn (string $a, string $b): int => $axes[$b][0] <=> $axes[$a][0] ?: strcmp($a, $b));

        $facets = [];
        foreach ($order as $axis) {
            $chosen = $selected[$axis] ?? [];
            $list = [];
            foreach ($axes[$axis][1] as $value => $count) {
                $list[] = new OptionValue((string) $value, $count);
            }
            usort($list, static fn (OptionValue $a, OptionValue $b): int => $b->count <=> $a->count ?: strcmp($a->value, $b->value));
            $kept = \array_slice($list, 0, ProductSearchQuery::MAX_VALUES_PER_AXIS);
            // A selected value cut by the limit is added after the kept ones, so the list may exceed the limit.
            foreach (\array_slice($list, ProductSearchQuery::MAX_VALUES_PER_AXIS) as $value) {
                if (\in_array($value->value, $chosen, true)) {
                    $kept[] = $value;
                }
            }
            $facets[] = new OptionFacet($axis, $kept);
        }

        return $facets;
    }

    /**
     * @param array<string, mixed> $lowest  the response of the search of the product with the lowest "from" price
     * @param array<string, mixed> $highest the response of the search of the product with the highest price
     *
     * @return array{int, int}|null
     */
    private static function priceOfTopHits(array $lowest, array $highest): ?array
    {
        $values = [];
        foreach ([$lowest, $highest] as $response) {
            $hits = self::map($response['hits'] ?? null)['hits'] ?? null;
            if (!\is_array($hits) || !array_is_list($hits)) {
                throw new SearchIndexError('Elasticsearch returned a search response without hits.');
            }
            if ([] === $hits) {
                return null;
            }
            $sort = self::map($hits[0])['sort'] ?? null;
            if (!\is_array($sort) || !array_is_list($sort) || [] === $sort) {
                throw new SearchIndexError('Elasticsearch returned a hit without its sort value.');
            }
            $values[] = self::int($sort[0]);
        }

        return [$values[0], $values[1]];
    }

    /**
     * @param array<string, mixed> $aggregations with the aggregations `min` and `max`
     *
     * @return array{int, int}|null
     */
    private static function priceOfAggregation(array $aggregations): ?array
    {
        $min = self::map($aggregations['min'] ?? null)['value'] ?? null;
        $max = self::map($aggregations['max'] ?? null)['value'] ?? null;

        // The aggregations answer in floats; the prices are whole grosze.
        return (\is_int($min) || \is_float($min)) && (\is_int($max) || \is_float($max)) ? [(int) $min, (int) $max] : null;
    }

    /**
     * @param array<string, mixed> $response
     */
    private static function total(array $response): int
    {
        return self::int(self::map(self::map($response['hits'] ?? null)['total'] ?? null)['value'] ?? null);
    }

    /**
     * The total of a listing of several searches: the count of the group with the conditions of the page.
     *
     * @param list<array<string, mixed>> $responses the responses of the multi search of the facets
     */
    private static function totalOfGroups(ProductSearchQuery $query, array $responses): ?int
    {
        foreach ($query->groups as $index => $group) {
            if ($group->total && isset($responses[$index])) {
                return self::total($responses[$index]);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    private static function aggregationsOf(array $response): array
    {
        return self::map($response['aggregations'] ?? null);
    }

    /**
     * @param array<string, mixed> $bucket a bucket with a reverse_nested sub-aggregation `product`
     */
    private static function productCount(array $bucket): int
    {
        return self::int(self::map($bucket['product'] ?? null)['doc_count'] ?? null);
    }

    /**
     * The sub-aggregations of the filter inside the nested aggregation of the variants.
     *
     * @param array<string, mixed> $aggregations
     *
     * @return array<string, mixed>
     */
    private static function matching(array $aggregations): array
    {
        return self::map(self::map(self::map($aggregations['variants'] ?? null)['matching'] ?? null));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function buckets(mixed $aggregation): array
    {
        $buckets = self::map($aggregation)['buckets'] ?? null;
        if (!\is_array($buckets)) {
            throw new SearchIndexError('Elasticsearch returned an aggregation without buckets.');
        }

        return array_values(array_map(self::map(...), $buckets));
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (!\is_array($value)) {
            throw new SearchIndexError('Elasticsearch returned a search response without the expected aggregations.');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function int(mixed $value): int
    {
        return \is_int($value) ? $value : throw new SearchIndexError('Elasticsearch returned a count that is not a number.');
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new SearchIndexError('Elasticsearch returned a bucket key that is not a string.');
    }
}
