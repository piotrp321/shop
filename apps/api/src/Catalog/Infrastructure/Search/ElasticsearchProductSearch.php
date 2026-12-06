<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\OptionFacet;
use App\Catalog\Application\Search\OptionValue;
use App\Catalog\Application\Search\ParameterFacet;
use App\Catalog\Application\Search\PriceRange;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchResult;
use App\Catalog\Application\Search\SearchUnavailable;
use Elastic\Elasticsearch\Client;

/**
 * A listing is one `_msearch` ({@see ProductSearchQuery}); a group of facets with more tokens than the size of terms
 * takes two more, and a phrase that matches nothing exactly is searched again with typos. An error of any part is the
 * error of the whole listing (503 for a transient one, 500 otherwise), never a listing with some facets missing.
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
     * A phrase is matched exactly first; only when it matches no product exactly (in the category, whatever the variant
     * conditions) is the listing searched again, whole (the page, the total and the facets), with typos (spec search,
     * "Zapytanie"). The variant conditions do not switch to typos, so the count at a value of a facet stays the total
     * after choosing it. The typo search of a frequent word matches nearly the products of the exact one and costs a
     * large part of the search, so it is paid only when needed.
     */
    public function search(ProductSearchCriteria $criteria): SearchResult
    {
        return $this->listing($criteria, typos: false) ?? $this->listing($criteria, typos: true) ?? throw new \LogicException('A search with typos always gives a listing.');
    }

    /**
     * @return SearchResult|null null when the phrase matches no product exactly
     */
    private function listing(ProductSearchCriteria $criteria, bool $typos): ?SearchResult
    {
        // Elasticsearch rejects from + size beyond the result window. A page starting at or after its end only
        // counts the matches; a page crossing it is cut at its end.
        $from = ($criteria->page - 1) * $criteria->perPage;
        [$from, $size] = $from >= $this->maxResultWindow ? [0, 0] : [$from, min($criteria->perPage, $this->maxResultWindow - $from)];

        $query = new ProductSearchQuery($criteria, $this->termsSize, $typos);
        $responses = $this->multiSearch($query->multiSearch($from, $size));

        $hits = self::map($responses[0]['hits'] ?? null);
        if (!\is_array($hits['hits'] ?? null)) {
            throw new SearchIndexError('Elasticsearch returned a search response without hits.');
        }
        // The page does not count its matches: the total is counted by a search of size 0, the search of the facets
        // of a phrase or the group with the conditions of the page.
        if ($query->facetsInOneSearch()) {
            $facets = $responses[1];
            // The products the phrase matches in the category, before the variant conditions of the page.
            $matched = self::total($facets);
            $aggregations = self::aggregationsOf($facets);
            $total = isset($aggregations[ProductSearchQuery::TOTAL]) ? self::int(self::map($aggregations[ProductSearchQuery::TOTAL])['doc_count'] ?? null) : $matched;
            if (!$typos && 0 === $matched) {
                return null;
            }
        } else {
            $facets = null;
            $total = self::totalOfGroups($query, $responses) ?? throw new SearchIndexError('Elasticsearch returned no response of the search counting the total.');
        }
        $items = [];
        foreach ($hits['hits'] as $hit) {
            $items[] = ProductIndexDefinition::document(\is_array($hit) ? ($hit['_source'] ?? null) : null);
        }

        $facts = [];
        foreach ($query->groups as $index => $group) {
            [$aggregations, $count] = null !== $facets
                ? self::groupOfOneSearch($facets, $index)
                // A group that only counts its products has no aggregations.
                : [isset($responses[1 + $index]['aggregations']) ? self::aggregationsOf($responses[1 + $index]) : [], $group->count ? self::total($responses[1 + $index]) : null];
            $facts[$index] = self::firstFacts($group, $criteria, $aggregations, $count);
        }
        $attributes = [];
        foreach ($query->attributes as $index => $attribute) {
            $attributes[$index] = self::firstAttributeFacts($attribute, null !== $facets
                ? self::map(self::aggregationsOf($facets)[ProductSearchQuery::attributeName($index)] ?? null)
                : self::aggregationsOf($responses[$query->firstAttributeSearch() + $index]));
        }
        $this->countOverflows($query, $criteria, $facts, $attributes);

        $prices = null;
        if ($query->priceOfProducts) {
            $prices = null !== $facets
                ? self::priceOfAggregation(self::map(self::aggregationsOf($facets)['prices'] ?? null))
                : self::priceOfTopHits($responses[1 + \count($query->groups)], $responses[2 + \count($query->groups)]);
        }

        return new SearchResult($items, $total, min($total, $this->maxResultWindow), self::facets($query, $criteria, $total, $facts, $prices, $attributes));
    }

    /**
     * The groups with more tokens than the size of terms, and the counts of the brands and the parameters with more
     * buckets than it, counted again by two more multi searches: first the axes (with the categories, the availability
     * and the selected values), the thirty brands, the ten parameter names and the thirty values of a selected
     * parameter, then the values of the axes and the parameter names found.
     *
     * @param array<int, array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool}> $facts
     * @param array<int, array{names: array<string, int>, values: array<string, array<string, int>>, overflow: bool}>                                                                                              $attributes
     */
    private function countOverflows(ProductSearchQuery $query, ProductSearchCriteria $criteria, array &$facts, array &$attributes): void
    {
        $overflowing = array_keys(array_filter($facts, static fn (array $one): bool => $one['overflow']));
        $overflowingAttributes = array_keys(array_filter($attributes, static fn (array $one): bool => $one['overflow']));
        if ([] === $overflowing && [] === $overflowingAttributes) {
            return;
        }

        [$responses, $attributeResponses] = $this->multiSearchOfTwo(
            [] === $overflowing ? [] : $query->axesSearches($overflowing),
            [] === $overflowingAttributes ? [] : $query->attributeTopSearches($overflowingAttributes),
        );
        $axes = [];
        foreach ($overflowing as $position => $index) {
            $aggregations = $query->facetsInOneSearch() ? self::groupOfOneSearch($responses[0], $index)[0] : self::aggregationsOf($responses[$position]);
            $facts[$index] = self::axesFacts($query->groups[$index], $criteria, $aggregations, $facts[$index]);
            if ($query->groups[$index]->freeAxes && [] !== $facts[$index]['axes']) {
                $axes[$index] = array_map(strval(...), array_keys($facts[$index]['axes']));
            }
        }
        $names = [];
        foreach ($overflowingAttributes as $position => $index) {
            $attribute = $query->attributes[$index];
            $aggregations = self::attributeAggregations($query, $attributeResponses, $position, $index);
            $one = ['names' => [], 'values' => [], 'overflow' => false];
            foreach (['names', 'top', 'chosen'] as $name) {
                if (isset($aggregations[$name])) {
                    foreach (self::buckets($aggregations[$name]) as $bucket) {
                        self::addAttributeBucket($attribute, $one, $bucket);
                    }
                }
            }
            $attributes[$index] = $one;
            $found = array_values(array_filter(
                array_map(strval(...), array_keys($one['names'])),
                static fn (string $name): bool => self::isFreeParameter($criteria, $name),
            ));
            if ([] !== $found) {
                $names[$index] = $found;
            }
        }
        if ([] === $axes && [] === $names) {
            return;
        }

        [$responses, $attributeResponses] = $this->multiSearchOfTwo(
            [] === $axes ? [] : $query->valuesSearches($axes),
            [] === $names ? [] : $query->attributeValuesSearches($names),
        );
        $position = 0;
        foreach ($axes as $index => $axisNames) {
            $aggregations = $query->facetsInOneSearch() ? self::groupOfOneSearch($responses[0], $index)[0] : self::aggregationsOf($responses[$position]);
            $aggregations = FacetGroup::NESTED === $query->groups[$index]->kind ? self::matching($aggregations) : $aggregations;
            $one = $facts[$index];
            foreach ($axisNames as $axisPosition => $axis) {
                $values = [];
                foreach (self::buckets($aggregations['values_'.$axisPosition] ?? null) as $bucket) {
                    $values[self::optionValue($query->groups[$index], self::string($bucket['key'] ?? null))] = self::bucketCount($query->groups[$index], $bucket);
                }
                $one['values'][$axis] = $values;
            }
            $facts[$index] = $one;
            ++$position;
        }
        $position = 0;
        foreach ($names as $index => $found) {
            $aggregations = self::attributeAggregations($query, $attributeResponses, $position, $index);
            foreach (array_keys($found) as $namePosition) {
                foreach (self::buckets($aggregations['values_'.$namePosition] ?? null) as $bucket) {
                    self::addAttributeBucket($query->attributes[$index], $attributes[$index], $bucket);
                }
            }
            ++$position;
        }
    }

    /**
     * Two lists of searches in one multi search.
     *
     * @param list<array<string, mixed>> $first
     * @param list<array<string, mixed>> $second
     *
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>} the responses of each list
     */
    private function multiSearchOfTwo(array $first, array $second): array
    {
        $responses = $this->multiSearch(self::withoutHeaders([...$first, ...$second]));

        return [\array_slice($responses, 0, \count($first)), \array_slice($responses, \count($first))];
    }

    /**
     * The aggregations of a count of the brands or the parameters in an overflow multi search: of its own search, or
     * of the one search of the facets with a phrase.
     *
     * @param list<array<string, mixed>> $responses the responses of the searches of the counts
     *
     * @return array<string, mixed>
     */
    private static function attributeAggregations(ProductSearchQuery $query, array $responses, int $position, int $index): array
    {
        return $query->facetsInOneSearch()
            ? self::map(self::aggregationsOf($responses[0])[ProductSearchQuery::attributeName($index)] ?? null)
            : self::aggregationsOf($responses[$position]);
    }

    /**
     * What a count of the brands or the parameters counted in the first multi search.
     *
     * @param array<string, mixed> $aggregations
     *
     * @return array{names: array<string, int>, values: array<string, array<string, int>>, overflow: bool}
     */
    private static function firstAttributeFacts(AttributeFacet $attribute, array $aggregations): array
    {
        $values = self::map($aggregations['values'] ?? null);
        $facts = ['names' => [], 'values' => [], 'overflow' => self::isCut($values)];
        foreach (self::buckets($values) as $bucket) {
            self::addAttributeBucket($attribute, $facts, $bucket);
        }

        return $facts;
    }

    /**
     * Counts a bucket of the brands (under the name '') or of the parameter tokens (a name or a value of a name).
     *
     * @param array{names: array<string, int>, values: array<string, array<string, int>>, overflow: bool} $facts
     * @param array<string, mixed>                                                                        $bucket
     */
    private static function addAttributeBucket(AttributeFacet $attribute, array &$facts, array $bucket): void
    {
        $key = self::string($bucket['key'] ?? null);
        $count = self::int($bucket['doc_count'] ?? null);
        if (AttributeFacet::BRAND === $attribute->kind) {
            $facts['values'][''][$key] = $count;

            return;
        }
        [$kind, $name, $value] = ProductFacetTokens::read($key);
        if (ProductFacetTokens::READ_AXIS === $kind) {
            $facts['names'][$name] = $count;
        } elseif (ProductFacetTokens::READ_OPTION === $kind) {
            $facts['values'][$name][$value] = $count;
        } else {
            throw new SearchIndexError('Elasticsearch returned a parameter bucket that is neither a name nor a value.');
        }
    }

    /**
     * Whether a parameter name is listed among the names without selection: not selected, and without a colon, which
     * the filter of the store (`p=<name>:<value>`) could not select (spec search, S12).
     */
    private static function isFreeParameter(ProductSearchCriteria $criteria, string $name): bool
    {
        foreach (array_keys($criteria->parameters) as $selected) {
            if ((string) $selected === $name) {
                return false;
            }
        }

        return !str_contains($name, ':');
    }

    /**
     * @param list<array{array<string, mixed>, array<string, mixed>}> $searches the header line and the body of every search
     *
     * @return list<array<string, mixed>> the response of every search, in order
     *
     * @throws SearchUnavailable when Elasticsearch or a part of the search failed transiently
     * @throws SearchIndexError  when a part of the search failed for good
     */
    private function multiSearch(array $searches): array
    {
        $body = [];
        foreach ($searches as [$header, $search]) {
            // Every search asks for the request cache (M6) unless its header says otherwise: the facets of the same
            // listing again are answered from it until the next refresh, a page of results is not cached (its entry is
            // large and seldom repeated before Varnish answers it).
            $body[] = $header + ['request_cache' => true];
            $body[] = $search;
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
            $responses[] = $part;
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
     * @return array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool}
     */
    private static function firstFacts(FacetGroup $group, ProductSearchCriteria $criteria, array $aggregations, ?int $count): array
    {
        $facts = ['axes' => [], 'values' => [], 'categories' => [], 'available' => 0, 'count' => $count, 'price' => null, 'overflow' => false];

        if (FacetGroup::TOKENS === $group->kind) {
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
     * What an overflowing group counted in the second multi search: the ten axes, the categories and the availability
     * of the tokens, and the values of the selected axes; the values of the axes come with the third one.
     *
     * @param array<string, mixed>                                                                                                                                                                     $aggregations
     * @param array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool} $facts
     *
     * @return array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool}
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
     * @param array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool} $facts
     * @param array{string, string, string}                                                                                                                                                            $token the token as {@see ProductFacetTokens::read()} gives it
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
     * @param array<int, array{axes: array<string, int>, values: array<string, array<string, int>>, categories: array<string, int>, available: int, count: int|null, price: array{int, int}|null, overflow: bool}> $facts
     * @param array{int, int}|null                                                                                                                                                                                 $prices     the price range of the buyable products, without options
     * @param array<int, array{names: array<string, int>, values: array<string, array<string, int>>, overflow: bool}>                                                                                              $attributes the counts of the brands and the parameters, by the position in {@see ProductSearchQuery::$attributes}
     */
    private static function facets(ProductSearchQuery $query, ProductSearchCriteria $criteria, int $total, array $facts, ?array $prices, array $attributes): SearchFacets
    {
        $buyable = $criteria->availableOnly || null !== $criteria->priceMin || null !== $criteria->priceMax;
        $categories = [];
        $available = $buyable ? $total : 0;
        $price = $prices;
        $freeAxes = [];
        $freeValues = [];
        $selectedValues = [];
        foreach ($query->groups as $index => $group) {
            $one = $facts[$index];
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

        $brands = [];
        $freeNames = [];
        $freeParameterValues = [];
        $selectedParameterValues = [];
        foreach ($query->attributes as $index => $attribute) {
            $one = $attributes[$index];
            match ($attribute->kind) {
                AttributeFacet::BRAND => $brands = $one['values'][''] ?? [],
                AttributeFacet::PARAMETERS => [$freeNames, $freeParameterValues] = [
                    array_filter($one['names'], static fn (string|int $name): bool => self::isFreeParameter($criteria, (string) $name), \ARRAY_FILTER_USE_KEY),
                    $one['values'],
                ],
                default => $selectedParameterValues[$attribute->name] = $one['values'][$attribute->name] ?? [],
            };
        }

        $options = [];
        foreach (self::axes($criteria->options, $total, $freeAxes, $freeValues, $selectedValues) as [$axis, $values]) {
            $options[] = new OptionFacet($axis, $values);
        }
        $parameters = [];
        foreach (self::axes($criteria->parameters, $total, $freeNames, $freeParameterValues, $selectedParameterValues) as [$name, $values]) {
            $parameters[] = new ParameterFacet($name, $values);
        }

        return new SearchFacets(
            $categories,
            $options,
            null === $price ? null : new PriceRange($price[0], $price[1]),
            $available,
            self::values($brands, $criteria->brands),
            $parameters,
        );
    }

    /**
     * The ten axes without selection with most products, each with its thirty values with most products, and every
     * selected axis (with all `total` products) with its values without its own condition, the selected values always
     * listed, also with 0 and beyond the thirtieth. Axes by products, then by name; values by products, then by value.
     * The options of the variants and the parameters of the products are listed alike.
     *
     * @param array<int|string, list<string>>   $chosen         the selected values per axis
     * @param array<string, int>                $freeAxes       axis => products
     * @param array<string, array<string, int>> $freeValues     axis => value => products
     * @param array<string, array<string, int>> $selectedValues selected axis => value => products, without its own condition
     *
     * @return list<array{string, list<OptionValue>}>
     */
    private static function axes(array $chosen, int $total, array $freeAxes, array $freeValues, array $selectedValues): array
    {
        $selected = [];
        foreach ($chosen as $axis => $values) {
            $selected[(string) $axis] = $values;
        }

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
        // A selected value without products stays in the list with 0 ({@see values()}).
        foreach (array_keys($selected) as $axis) {
            $axes[$axis] = [$total, $selectedValues[$axis] ?? []];
        }

        $order = array_map(strval(...), array_keys($axes));
        usort($order, static fn (string $a, string $b): int => $axes[$b][0] <=> $axes[$a][0] ?: strcmp($a, $b));

        $facets = [];
        foreach ($order as $axis) {
            $facets[] = [$axis, self::values($axes[$axis][1], $selected[$axis] ?? [])];
        }

        return $facets;
    }

    /**
     * The thirty values with most products, by products, then by value, and after them the selected values cut by the
     * limit (so the list may exceed it), a selected value without products with 0.
     *
     * @param array<int|string, int> $counts value => products
     * @param list<string>           $chosen the selected values
     *
     * @return list<OptionValue>
     */
    private static function values(array $counts, array $chosen): array
    {
        $list = [];
        foreach ($counts as $value => $count) {
            $list[] = new OptionValue((string) $value, $count);
        }
        foreach ($chosen as $value) {
            if (!\array_key_exists($value, $counts)) {
                $list[] = new OptionValue($value, 0);
            }
        }
        usort($list, static fn (OptionValue $a, OptionValue $b): int => $b->count <=> $a->count ?: strcmp($a->value, $b->value));
        $kept = \array_slice($list, 0, ProductSearchQuery::MAX_VALUES_PER_AXIS);
        foreach (\array_slice($list, ProductSearchQuery::MAX_VALUES_PER_AXIS) as $value) {
            if (\in_array($value->value, $chosen, true)) {
                $kept[] = $value;
            }
        }

        return $kept;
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
     * @param list<array<string, mixed>> $responses the responses of the multi search, the page first
     */
    private static function totalOfGroups(ProductSearchQuery $query, array $responses): ?int
    {
        foreach ($query->groups as $index => $group) {
            if ($group->total && isset($responses[1 + $index])) {
                return self::total($responses[1 + $index]);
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
