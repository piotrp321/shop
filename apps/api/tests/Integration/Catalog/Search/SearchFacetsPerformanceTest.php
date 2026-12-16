<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Domain\Product\VariantAxes;
use App\Catalog\Infrastructure\Search\ProductSearchQuery;
use Elastic\Elasticsearch\Response\Elasticsearch;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A measurement, not a check: the `took` of the multi search of a listing (the page and the facet searches) on a
 * generated catalog and the size of the index.
 * Skipped unless SEARCH_PERF=1, so the usual test run does not pay for it:
 *
 *   docker compose exec -e SEARCH_PERF=1 api vendor/bin/phpunit --filter SearchFacetsPerformanceTest
 *
 * SEARCH_PERF_PRODUCTS (default 5000) and SEARCH_PERF_AXES (axes per product, 1 or 2, default 2, the limit of Catalog)
 * tune the set. The numbers go to the standard error output; they say nothing about the target scale.
 */
#[Group('performance')]
final class SearchFacetsPerformanceTest extends TestCase
{
    use UsesTemporarySearchAlias;

    private const int REPEATS = 15;

    public function testMeasureTheFacetAggregations(): void
    {
        if ('1' !== getenv('SEARCH_PERF')) {
            self::markTestSkipped('Set SEARCH_PERF=1 to run the measurement.');
        }
        $products = (int) (getenv('SEARCH_PERF_PRODUCTS') ?: 5000);
        $axesPerProduct = (int) (getenv('SEARCH_PERF_AXES') ?: 2);
        if ($axesPerProduct < 1 || $axesPerProduct > VariantAxes::MAX_AXES) {
            throw new \InvalidArgumentException(\sprintf('SEARCH_PERF_AXES must be between 1 and %d (a product has %d axes at most), got %d.', VariantAxes::MAX_AXES, VariantAxes::MAX_AXES, $axesPerProduct));
        }
        $this->maintenance()->setup();
        $client = self::esClient();

        $documents = self::catalog($products, $axesPerProduct);
        foreach (array_chunk(FacetFixtures::bulk($documents), 1000) as $chunk) {
            $response = $client->bulk(['index' => $this->alias(), 'body' => $chunk]);
            \assert($response instanceof Elasticsearch);
            self::assertFalse($response->asArray()['errors'] ?? true, 'Bulk indexing failed.');
        }
        $client->indices()->refresh(['index' => $this->alias()]);
        $client->indices()->forcemerge(['index' => $this->alias(), 'max_num_segments' => 1]);

        $client->indices()->flush(['index' => $this->alias()]);
        // The segment size, not store.size: this stack reports a few hundred bytes of store for a merged index.
        $segments = $client->cat()->segments(['index' => $this->alias(), 'h' => 'docs.count,size', 'format' => 'json']);
        \assert($segments instanceof Elasticsearch);
        fwrite(\STDERR, \sprintf("\n%d products, %d axes per product, Lucene documents and segment size: %s\n", $products, $axesPerProduct, json_encode($segments->asArray(), \JSON_THROW_ON_ERROR)));

        $criteria = [
            'no filters' => new ProductSearchCriteria(1, 24),
            'one axis' => new ProductSearchCriteria(1, 24, options: ['Kolor' => ['Kolor 01', 'Kolor 02']]),
            'two axes, price, available' => new ProductSearchCriteria(1, 24, availableOnly: true, priceMin: 8000, priceMax: 20000, options: ['Kolor' => ['Kolor 01'], 'Rozmiar' => ['Rozmiar 01', 'Rozmiar 02']]),
        ];
        foreach ($criteria as $label => $one) {
            $took = [];
            // The first multi search of the listing, every search without the request cache.
            $body = [];
            $query = new ProductSearchQuery($one);
            foreach ([...$query->pageSearches(0, 24), ...$query->facetSearches()] as [, $search]) {
                $body[] = ['request_cache' => false];
                $body[] = $search;
            }
            for ($i = 0; $i < self::REPEATS; ++$i) {
                $response = $client->msearch(['index' => $this->alias(), 'body' => $body]);
                \assert($response instanceof Elasticsearch);
                $ms = $response->asArray()['took'];
                \assert(\is_int($ms));
                $took[] = $ms;
            }
            sort($took);
            fwrite(\STDERR, \sprintf("  %-28s median took %d ms (min %d, max %d, %d runs)\n", $label, $took[intdiv(self::REPEATS, 2)], $took[0], $took[self::REPEATS - 1], self::REPEATS));
        }
        $this->addToAssertionCount(1);
    }

    /**
     * Ten axes with 45 values each (skewed); a product has $axesPerProduct of them and up to 6 variants, each with a
     * value of every axis of the product. A variant that repeats the options of another one of the product is left out
     * (the options of the variants of a product are different).
     *
     * @return list<ProductDocument>
     */
    private static function catalog(int $count, int $axesPerProduct): array
    {
        // An own engine, not the global one (mt_srand): code outside the test that draws from the global generator
        // meanwhile would change the set. The same sequence as mt_srand() and mt_rand().
        $random = new Randomizer(new Mt19937(20_261_107));
        $axes = ['Kolor', 'Rozmiar', 'Materiał', 'Długość', 'Waga', 'Pojemność', 'Wzór', 'Sezon', 'Płeć', 'Marka'];
        $value = static fn (string $axis): string => \sprintf('%s %02d', $axis, (int) floor(45 * ($random->nextInt() / mt_getrandmax()) ** 2.5) + 1);

        $products = [];
        for ($p = 0; $p < $count; ++$p) {
            $axes = $random->shuffleArray($axes);
            $own = \array_slice($axes, 0, $axesPerProduct);
            $variants = [];
            $tuples = [];
            for ($v = $random->getInt(4, 6); $v > 0; --$v) {
                $options = [];
                foreach ($own as $axis) {
                    $options[$axis] = $value($axis);
                }
                if (isset($tuples[json_encode($options, \JSON_THROW_ON_ERROR)])) {
                    continue;
                }
                $tuples[json_encode($options, \JSON_THROW_ON_ERROR)] = true;
                $priced = $random->getInt(1, 10) > 1;
                $variants[] = FacetFixtures::variant($options, $priced ? $random->getInt(50, 300) * 100 : null, $priced && $random->getInt(1, 10) <= 6);
            }
            $products[] = FacetFixtures::product(\sprintf('f%05d', $p), $variants);
        }

        return $products;
    }
}
