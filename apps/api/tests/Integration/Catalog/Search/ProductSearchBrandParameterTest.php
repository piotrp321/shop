<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\OptionFacet;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Application\Search\VariantDocument;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
use App\Tests\Factory\ProductDocumentFactory;
use PHPUnit\Framework\TestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The brand and the filterable parameters of the real Elasticsearch on a temporary index: the filters, their facets
 * and the phrase (docs/features/search-completeness/spec.md, Z5-Z7). The whole catalog of edge cases is compared with
 * the model in {@see ListingEquivalenceTest}; these tests name the rules.
 */
final class ProductSearchBrandParameterTest extends TestCase
{
    use Factories;
    use UsesTemporarySearchAlias;

    protected function setUp(): void
    {
        $this->maintenance()->setup();
    }

    public function testSeveralBrandsMeanAnyOfThem(): void
    {
        $this->indexJackets();

        self::assertSame(['Kurtka 1', 'Kurtka 2', 'Kurtka 3'], $this->names(new ProductSearchCriteria(1, 24, brands: ['Nike', 'Adidas'])));
        self::assertSame(['Kurtka 4'], $this->names(new ProductSearchCriteria(1, 24, brands: ['Puma'])));
        // The brand is compared as written in the product: case counts, an unknown brand is an empty result.
        self::assertSame([], $this->names(new ProductSearchCriteria(1, 24, brands: ['nike'])));
        self::assertSame([], $this->names(new ProductSearchCriteria(1, 24, brands: ['Reebok'])));
    }

    public function testValuesOfOneParameterMeanAnyAndSeveralParametersMeanAll(): void
    {
        $this->indexJackets();

        self::assertSame(['Kurtka 1', 'Kurtka 2', 'Kurtka 4'], $this->names(new ProductSearchCriteria(1, 24, parameters: ['Materiał' => ['skóra', 'nylon']])));
        self::assertSame(['Kurtka 2'], $this->names(new ProductSearchCriteria(1, 24, parameters: ['Materiał' => ['skóra', 'nylon'], 'Kraj' => ['Niemcy']])));
        self::assertSame([], $this->names(new ProductSearchCriteria(1, 24, parameters: ['Materiał' => ['skóra'], 'Kraj' => ['Chiny']])));
        self::assertSame([], $this->names(new ProductSearchCriteria(1, 24, parameters: ['Nieznany' => ['x']])));
        self::assertSame(['Kurtka 1'], $this->names(new ProductSearchCriteria(1, 24, brands: ['Nike'], parameters: ['Materiał' => ['skóra', 'nylon']])));
    }

    public function testTheBrandFacetLeavesOutItsOwnConditionAndListsSelectedBrandsWithZero(): void
    {
        $this->indexJackets();

        $all = $this->facets(new ProductSearchCriteria(1, 24));
        $selected = $this->facets(new ProductSearchCriteria(1, 24, brands: ['Nike', 'Reebok'], parameters: ['Materiał' => ['len']]));

        // The count then the name; no brand condition in its own facet, every other condition in it.
        self::assertSame([['Nike', 2], ['Adidas', 1], ['Puma', 1]], $this->brands($all));
        self::assertSame([['Nike', 1], ['Reebok', 0]], $this->brands($selected));
    }

    public function testTheFacetOfAParameterLeavesOutItsOwnConditionOnly(): void
    {
        $this->indexJackets();

        $facets = $this->facets(new ProductSearchCriteria(1, 24, brands: ['Nike', 'Adidas'], parameters: ['Materiał' => ['skóra'], 'Kraj' => ['Polska']]));

        // Kraj without its own condition: the Nike and Adidas jackets of leather.
        // Materiał without its own condition: the Nike and Adidas jackets made in Poland.
        self::assertSame([
            ['Kraj', [['Polska', 1]]],
            ['Materiał', [['len', 1], ['skóra', 1]]],
        ], $this->parameters($facets));
    }

    public function testUnselectedParametersAreRankedByTheirProductsAndASelectedOneComesBeforeThem(): void
    {
        $this->index(
            self::product('A', parameters: ['Rzadki' => 'a', 'Częsty' => 'x']),
            self::product('B', parameters: ['Częsty' => 'x', 'Średni' => 'm']),
            self::product('C', parameters: ['Częsty' => 'y', 'Średni' => 'm']),
            self::product('D', parameters: ['Wybrany' => 'w']),
        );

        self::assertSame(['Częsty', 'Średni', 'Rzadki', 'Wybrany'], array_column($this->parameters($this->facets(new ProductSearchCriteria(1, 24))), 0));
        // The selected parameter has `total` products, as a selected axis.
        self::assertSame('Wybrany', $this->parameters($this->facets(new ProductSearchCriteria(1, 24, parameters: ['Wybrany' => ['w']])))[0][0]);
    }

    public function testAParameterNameWithAColonIsNotOfferedButStillFilters(): void
    {
        $this->index(
            self::product('A', parameters: ['Skala 1:50' => 'x', 'Kraj' => 'Polska']),
            self::product('B', parameters: ['Skala 1:50' => 'y']),
        );

        self::assertSame(['Kraj'], array_column($this->parameters($this->facets(new ProductSearchCriteria(1, 24))), 0));
        self::assertSame(['A'], $this->names(new ProductSearchCriteria(1, 24, parameters: ['Skala 1:50' => ['x']])));
    }

    public function testTheTenParametersAndThirtyValuesWithMostProductsAreListed(): void
    {
        $documents = [];
        for ($i = 1; $i <= 40; ++$i) {
            // Twelve names, the first ones on more products; one name with forty values.
            $parameters = ['Seria' => \sprintf('s%02d', $i)];
            for ($n = 1; $n <= 12; ++$n) {
                if (0 === $i % $n || 1 === $n) {
                    $parameters[\sprintf('P%02d', $n)] = 'v';
                }
            }
            $documents[] = self::product('Produkt '.$i, parameters: $parameters);
        }
        $this->index(...$documents);

        $facets = $this->facets(new ProductSearchCriteria(1, 24))->parameters;

        self::assertCount(10, $facets);
        self::assertSame('P01', $facets[0]->axis);
        $series = array_values(array_filter($facets, static fn (OptionFacet $facet): bool => 'Seria' === $facet->axis));
        self::assertCount(1, $series);
        self::assertCount(30, $series[0]->values);
    }

    public function testPastTheSizeOfTermsOnlyTheParametersCountedAgainAreListed(): void
    {
        $documents = [];
        for ($i = 1; $i <= 40; ++$i) {
            // Nine names on all 40 products, Seria on all 40 with a value each, K on 35, Z on 5 with a value each.
            $parameters = ['Seria' => \sprintf('s%02d', $i)];
            for ($n = 1; $n <= 9; ++$n) {
                $parameters[\sprintf('P%02d', $n)] = 'v';
            }
            if ($i <= 35) {
                $parameters['K'] = 'v';
            }
            if ($i <= 5) {
                $parameters['Z'] = 'z'.$i;
            }
            $documents[] = self::product('Produkt '.$i, parameters: $parameters);
        }
        $this->index(...$documents);

        // Terms of 50 tokens keep the nine names, K and the 40 values of Seria and leave out Z: the ten names with most
        // products (the nine and Seria, 40 each) are counted again, Seria to its thirty values (30 products). K (35
        // products, never counted again) is still not listed in place of Seria, which is on more products.
        $search = new ElasticsearchProductSearch(self::clientFactory()->create(5.0), $this->alias(), termsSize: 50);
        $facets = $search->facets(new ProductSearchCriteria(1, 24))->parameters;

        self::assertSame(
            ['P01', 'P02', 'P03', 'P04', 'P05', 'P06', 'P07', 'P08', 'P09', 'Seria'],
            array_map(static fn (OptionFacet $facet): string => $facet->axis, $facets),
        );
        self::assertCount(30, $facets[9]->values);
    }

    public function testThePhraseMatchesTheBrand(): void
    {
        $this->index(
            self::product('Plecak', brand: 'Tarvik'),
            self::product('Czapka', brand: 'Nord'),
            self::product('Tarvik Mini'),
        );

        // A brand that is not a part of the name, in lower case and without Polish letters, together with a word of the name.
        self::assertSame(['Plecak', 'Tarvik Mini'], $this->phrase('tarvik'));
        self::assertSame(['Plecak'], $this->phrase('tarvik plecak'));
    }

    public function testTyposAreSearchedOnlyWhenNothingMatchesExactly(): void
    {
        $this->index(self::product('Kurtka puchowa'), self::product('Kurtyna'));

        self::assertSame(['Kurtka puchowa'], $this->phrase('kurtak'));
        // An exact hit keeps the typos out: "kurtyna" is a word of one product, "kurtka" of the other.
        self::assertSame(['Kurtyna'], $this->phrase('kurtyna'));
        self::assertSame([], $this->phrase('zzzzzz'));
    }

    private function indexJackets(): void
    {
        $this->index(
            self::product('Kurtka 1', brand: 'Nike', parameters: ['Materiał' => 'skóra', 'Kraj' => 'Polska']),
            self::product('Kurtka 2', brand: 'Adidas', parameters: ['Materiał' => 'nylon', 'Kraj' => 'Niemcy']),
            self::product('Kurtka 3', brand: 'Nike', parameters: ['Materiał' => 'len', 'Kraj' => 'Polska']),
            self::product('Kurtka 4', brand: 'Puma', parameters: ['Materiał' => 'skóra']),
            self::product('Kurtka 5'),
        );
    }

    /**
     * @return list<string>
     */
    private function names(ProductSearchCriteria $criteria): array
    {
        $names = array_map(static fn (ProductDocument $d): string => $d->name, $this->search()->search($criteria)->items);
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    private function phrase(string $phrase): array
    {
        return $this->names(new ProductSearchCriteria(1, 24, phrase: $phrase));
    }

    private function facets(ProductSearchCriteria $criteria): SearchFacets
    {
        return $this->search()->facets($criteria);
    }

    /**
     * @return list<array{string, int}>
     */
    private function brands(SearchFacets $facets): array
    {
        return array_map(static fn ($brand): array => [$brand->value, $brand->count], $facets->brands);
    }

    /**
     * @return list<array{string, list<array{string, int}>}>
     */
    private function parameters(SearchFacets $facets): array
    {
        return array_map(static fn (OptionFacet $facet): array => [
            $facet->axis,
            array_map(static fn ($value): array => [$value->value, $value->count], $facet->values),
        ], $facets->parameters);
    }

    private function search(): ElasticsearchProductSearch
    {
        return new ElasticsearchProductSearch(self::clientFactory()->create(5.0), $this->alias());
    }

    private function index(ProductDocument ...$documents): void
    {
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(5.0), $this->alias());
        foreach ($documents as $document) {
            $indexer->index($document);
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }

    /**
     * @param array<string, string> $parameters
     */
    private static function product(string $name, ?string $brand = null, array $parameters = []): ProductDocument
    {
        return ProductDocumentFactory::createOne([
            'name' => $name,
            'brand' => $brand,
            'filterableParameters' => array_map(
                static fn (string $parameter, string $value): array => ['name' => $parameter, 'value' => $value],
                array_map(strval(...), array_keys($parameters)),
                array_values($parameters),
            ),
            'variants' => [new VariantDocument(1000, true, [])],
            'fromGross' => 1000,
            'status' => ProductStatus::Published,
        ]);
    }
}
