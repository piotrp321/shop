<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
use App\Catalog\Infrastructure\Search\ProductSearchQuery;
use Elastic\Elasticsearch\Response\Elasticsearch;
use PHPUnit\Framework\TestCase;

/**
 * The protection of drafts in the public API (docs/features/admin-queries/spec.md, D13): the alias `<alias>-published`
 * has a filter on `status: published`, so a draft never comes back from a search of the store, even from one that has no
 * condition on the status; and the adapter of the store reads only through that alias and only with searches.
 */
final class PublishedAliasTest extends TestCase
{
    use UsesTemporarySearchAlias;

    private const array STATUS_CONDITION = ['term' => ['status' => 'published']];

    /** @var array<string, true> the ids of the draft twins */
    private array $drafts = [];

    protected function setUp(): void
    {
        $this->maintenance()->setup();
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(10.0), $this->alias());
        $drafts = 0;
        foreach (EdgeCaseCatalog::products() as $document) {
            $indexer->index($document);
            // A draft twin of every product: the same fields, so it matches every query the product matches.
            if (ProductStatus::Published === $document->status) {
                $twin = self::draftTwin($document);
                $indexer->index($twin);
                $this->drafts[$twin->id] = true;
                ++$drafts;
            }
        }
        self::assertGreaterThan(10, $drafts);
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }

    public function testADraftDoesNotComeBackFromAnyQueryOfTheStoreEvenWithoutTheConditionOnTheStatus(): void
    {
        $criteria = EdgeCaseCatalog::criteria();
        self::assertNotEmpty($criteria);
        $drafts = 0;
        foreach ($criteria as $label => $one) {
            // The exact searches and those with typos, which a listing without an exact match sends.
            $searches = array_column([...self::searchesOf(new ProductSearchQuery($one)), ...self::searchesOf(new ProductSearchQuery($one, typos: true))], 1);
            $withoutStatus = array_map(self::withoutStatusCondition(...), $searches);
            self::assertStringNotContainsString('"status"', json_encode($withoutStatus, \JSON_THROW_ON_ERROR), $label);

            $viaPublished = $this->multiSearch($this->alias().'-published', $withoutStatus);
            $explicit = $this->multiSearch($this->alias(), $searches);
            $viaMain = $this->multiSearch($this->alias(), $withoutStatus);

            foreach ($viaPublished as $position => $response) {
                // The alias filter does what the condition of the query does: the same matches and the same facets.
                self::assertSame(self::esValue($explicit[$position], 'hits', 'total'), self::esValue($response, 'hits', 'total'), $label);
                // The aggregations of several shards come back in any order of their names.
                self::assertSame(self::byName(self::esValue($explicit[$position], 'aggregations')), self::byName(self::esValue($response, 'aggregations')), $label);
                $hits = self::esValue($response, 'hits', 'hits');
                self::assertIsArray($hits);
                foreach ($hits as $hit) {
                    $id = self::esValue($hit, '_id');
                    self::assertIsString($id);
                    self::assertArrayNotHasKey($id, $this->drafts, $label.': a draft came back');
                }
                // The control: the same search without the alias filter does reach drafts.
                $drafts += self::total($viaMain[$position]) - self::total($response);
            }
        }

        self::assertGreaterThan(0, $drafts, 'No query matched a draft without the filter of the alias, so the test proves nothing.');
    }

    public function testTheAdapterOfTheStoreCallsOnlySearchesOfThePublishedAlias(): void
    {
        foreach ([null, 1] as $termsSize) {
            $recording = new RecordingSearchHttpClient(self::clientFactory()->httpClient(10.0));
            $client = self::clientFactory()->createWith($recording);
            $search = null === $termsSize
                ? new ElasticsearchProductSearch($client, $this->alias())
                : new ElasticsearchProductSearch($client, $this->alias(), termsSize: $termsSize);

            foreach (EdgeCaseCatalog::criteria() as $one) {
                $search->search($one);
            }

            self::assertNotEmpty($recording->requests);
            $allowed = '#^POST /'.preg_quote($this->alias(), '#').'-published/_(?:msearch|search|count)$#';
            foreach ($recording->paths() as $call) {
                self::assertMatchesRegularExpression($allowed, $call, 'The adapter of the store read something else than a search of the published alias.');
            }
        }
    }

    public function testTheListingOfTheStoreHasNoDraftAndCountsOnlyPublishedProducts(): void
    {
        $search = new ElasticsearchProductSearch(self::clientFactory()->create(10.0), $this->alias());

        $result = $search->search(new ProductSearchCriteria(1, 100));

        $published = \count(array_filter(EdgeCaseCatalog::products(), static fn (ProductDocument $d): bool => ProductStatus::Published === $d->status));
        self::assertSame($published, $result->total);
        foreach ($result->items as $item) {
            self::assertSame(ProductStatus::Published, $item->status);
        }
    }

    /**
     * The value with the keys of every map in their order of the text (the order of a list is kept).
     */
    private static function byName(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        $value = array_map(self::byName(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $response
     */
    private static function total(array $response): int
    {
        $total = self::esValue($response, 'hits', 'total', 'value');

        return \is_int($total) ? $total : 0;
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * The page, the count and the facets of a listing, as the pairs of header and body.
     *
     * @return list<array{array<string, mixed>, array<string, mixed>}>
     */
    private static function searchesOf(ProductSearchQuery $query): array
    {
        return [...$query->pageSearches(0, 24), ...$query->facetSearches()];
    }

    /**
     * @param array<string, mixed> $search
     *
     * @return array<string, mixed>
     */
    private static function withoutStatusCondition(array $search): array
    {
        $strip = static function (mixed $node) use (&$strip): mixed {
            if (!\is_array($node)) {
                return $node;
            }
            $kept = [];
            foreach ($node as $key => $value) {
                if (self::STATUS_CONDITION === $value) {
                    continue;
                }
                $kept[$key] = $strip($value);
            }

            return array_is_list($node) ? array_values($kept) : $kept;
        };
        $stripped = $strip($search);
        \assert(\is_array($stripped));

        /** @var array<string, mixed> $stripped */
        return $stripped;
    }

    /**
     * @param list<array<string, mixed>> $searches
     *
     * @return list<array<string, mixed>>
     */
    private function multiSearch(string $index, array $searches): array
    {
        $body = [];
        foreach ($searches as $search) {
            $body[] = new \stdClass();
            $body[] = $search;
        }
        $response = self::esClient()->msearch(['index' => $index, 'body' => $body]);
        \assert($response instanceof Elasticsearch);
        $responses = $response->asArray()['responses'] ?? null;
        \assert(\is_array($responses));
        foreach ($responses as $part) {
            self::assertIsArray($part);
            self::assertArrayNotHasKey('error', $part);
        }

        /** @var list<array<string, mixed>> $responses */
        return $responses;
    }

    private static function draftTwin(ProductDocument $document): ProductDocument
    {
        return new ProductDocument(
            'd'.substr($document->id, 1),
            $document->version,
            $document->name,
            $document->publicId + 1_000_000,
            $document->shortDescription,
            $document->mainCategoryId,
            $document->mainCategoryPath,
            $document->categoryIds,
            $document->categoryAncestorIds,
            $document->mainImage,
            $document->categoryNames,
            $document->variants,
            $document->fromGross,
            ProductStatus::Draft,
        );
    }
}
