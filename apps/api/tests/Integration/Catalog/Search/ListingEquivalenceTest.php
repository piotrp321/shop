<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The whole listing (total, first page, category, option, price and availability facets) of the real Elasticsearch
 * against the model of the spec computed in PHP ({@see ListingOracle}) on the catalog of edge cases
 * ({@see EdgeCaseCatalog}), for every criterion of the catalog (spec search, "Testy", "Zgodność modelu R", criterion 10).
 */
final class ListingEquivalenceTest extends TestCase
{
    use UsesTemporarySearchAlias;

    /** How many differences the message of a failure shows. */
    private const int SHOWN = 3;

    protected function setUp(): void
    {
        $this->maintenance()->setup();
    }

    public function testTheCatalogHasTheEdgeCasesOfTheOverflow(): void
    {
        $oracle = new ListingOracle(EdgeCaseCatalog::products(), EdgeCaseCatalog::matchesPhrase(...));

        $all = $oracle->listing(new ProductSearchCriteria(1, 24, categoryId: EdgeCaseCatalog::DUZE));
        $axes = array_column($all['options'], 0);
        // Eleven axes beyond the hub: a tie at the tenth.
        self::assertCount(10, $axes);
        self::assertSame(['O09', 'O10'], \array_slice($axes, 8));
        $long = array_column(array_column($all['options'], 1, 0)[EdgeCaseCatalog::DLUGOSC], 0);
        // 34 values, the thirtieth ties with the thirty-first; the value on most variants is not among them.
        self::assertCount(30, $long);
        self::assertSame('d30', $long[29]);
        self::assertNotContains('d34', $long);

        $hub = $oracle->listing(new ProductSearchCriteria(1, 24, options: [EdgeCaseCatalog::HUB => ['h']]));
        // The selected hub takes no place of an axis without selection: ten partners besides it, O12 cut by the tie.
        self::assertCount(11, $hub['options']);
        self::assertNotContains('O12', array_column($hub['options'], 0));

        $selected = $oracle->listing(new ProductSearchCriteria(1, 24, options: [EdgeCaseCatalog::DLUGOSC => ['d33', 'd99']]));
        $values = array_column($selected['options'], 1, 0)[EdgeCaseCatalog::DLUGOSC];
        // The selected values beyond the thirtieth and without products come after the thirty.
        self::assertSame([['d33', 1], ['d99', 0]], \array_slice($values, 30));
    }

    /**
     * The size of terms of the search: the default, and 1, so that every group of facets with more than one token takes
     * the way of the overflow (spec search, "Fasety").
     *
     * @return iterable<string, array{int|null}>
     */
    public static function termsSizes(): iterable
    {
        yield 'every token in one search' => [null];
        yield 'every group overflowing' => [1];
    }

    #[DataProvider('termsSizes')]
    public function testTheListingEqualsTheModelOfTheSpecForEveryCriterion(?int $termsSize): void
    {
        $documents = EdgeCaseCatalog::products();
        $this->index($documents);

        $this->assertEveryCriterionEqualsTheOracle($documents, $termsSize);
    }

    #[DataProvider('termsSizes')]
    public function testTheListingEqualsTheModelOfTheSpecAfterChangesOfExistingProducts(?int $termsSize): void
    {
        $this->index(EdgeCaseCatalog::products());
        $changed = EdgeCaseCatalog::changed();
        $this->index($changed);

        $byId = [];
        foreach ([...EdgeCaseCatalog::products(), ...$changed] as $document) {
            $byId[$document->id] = $document;
        }
        $this->assertEveryCriterionEqualsTheOracle(array_values($byId), $termsSize);
    }

    /**
     * @param list<ProductDocument> $documents the documents in the index
     * @param int|null              $termsSize the size of terms of the search, its default without one
     */
    private function assertEveryCriterionEqualsTheOracle(array $documents, ?int $termsSize): void
    {
        $oracle = new ListingOracle($documents, EdgeCaseCatalog::matchesPhrase(...));
        $client = self::clientFactory()->create(10.0);
        $search = null === $termsSize
            ? new ElasticsearchProductSearch($client, $this->alias())
            : new ElasticsearchProductSearch($client, $this->alias(), termsSize: $termsSize);

        $criteria = EdgeCaseCatalog::criteria();
        $differences = [];
        foreach ($criteria as $label => $one) {
            $expected = $oracle->listing($one);
            $result = $search->search($one);
            $facets = $search->facets($one);
            $actual = ListingOracle::shape($result, $facets);
            // The store leaves the count of the page out and takes it from the facets: the same page, and the total of
            // the facets is the one of the list (also for a phrase that falls back to typos).
            $uncounted = $search->search(self::withoutCount($one));
            if ($result->items != $uncounted->items || null !== $uncounted->total || null !== $uncounted->reachable || [$result->total, $result->reachable] !== [$facets->total, $facets->reachable]) {
                $differences[] = ['criteria' => $label, 'expected' => 'the page without the count equal to the counted one, the facets with its total', 'actual' => [$uncounted, $facets->total, $facets->reachable]];
            }
            if (null !== $termsSize) {
                // Past the size of terms over `attrs` the ranking of the unselected parameters is approximate (spec,
                // "Ryzyka"): the names may differ, the values of a name listed in both and the selected ones may not.
                [$expected, $actual] = self::withoutApproximateParameters($expected, $actual, $one);
            }
            if ($expected !== $actual) {
                $differences[] = ['criteria' => $label, 'expected' => $expected, 'actual' => $actual];
            }
        }

        self::assertSame([], \array_slice($differences, 0, self::SHOWN), \sprintf('%d of %d criteria differ from the model of the spec.', \count($differences), \count($criteria)));
    }

    private static function withoutCount(ProductSearchCriteria $criteria): ProductSearchCriteria
    {
        return new ProductSearchCriteria(
            $criteria->page,
            $criteria->perPage,
            $criteria->categoryId,
            $criteria->phrase,
            $criteria->options,
            $criteria->priceMin,
            $criteria->priceMax,
            $criteria->availableOnly,
            $criteria->sort(),
            $criteria->facetCategoryIds,
            $criteria->brands,
            $criteria->parameters,
            count: false,
        );
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private static function withoutApproximateParameters(array $expected, array $actual, ProductSearchCriteria $criteria): array
    {
        $selected = array_map(strval(...), array_keys($criteria->parameters));
        $expectedFacets = \is_array($expected['parameters']) ? $expected['parameters'] : [];
        $expectedNames = array_column($expectedFacets, 0);
        $kept = [];
        foreach (\is_array($actual['parameters']) ? $actual['parameters'] : [] as $facet) {
            if (\is_array($facet) && (\in_array($facet[0], $selected, true) || \in_array($facet[0], $expectedNames, true))) {
                $kept[] = $facet;
            }
        }
        $actual['parameters'] = $kept;
        $keptNames = array_column($kept, 0);
        $expected['parameters'] = array_values(array_filter(
            $expectedFacets,
            static fn (mixed $facet): bool => \is_array($facet) && \in_array($facet[0], $keptNames, true),
        ));

        return [$expected, $actual];
    }

    /**
     * @param list<ProductDocument> $documents
     */
    private function index(array $documents): void
    {
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(10.0), $this->alias());
        foreach ($documents as $document) {
            $indexer->index($document);
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }
}
