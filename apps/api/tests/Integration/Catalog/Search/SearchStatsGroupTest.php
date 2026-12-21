<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\VariantDocument;
use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Infrastructure\Search\ElasticsearchBackofficeProductSource;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexStatus;
use App\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
use App\Catalog\Infrastructure\Search\ElasticsearchSubtreeProductIds;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Catalog\Infrastructure\Search\SearchStatsGroup;
use App\Tests\Factory\ProductDocumentFactory;
use Elastic\Elasticsearch\Response\Elasticsearch;
use PHPUnit\Framework\TestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Every search of the API is counted by Elasticsearch in the statistics group of its kind (SearchStatsGroup), so
 * `_stats/search?groups=*` gives the queries and their time per kind (docs/features/search/spec.md, "Grupy statystyk"),
 * on a temporary index of the real Elasticsearch.
 */
final class SearchStatsGroupTest extends TestCase
{
    use Factories;
    use UsesTemporarySearchAlias;

    private const string CATEGORY = '00000000-0000-4000-8000-0000000000c1';
    private const string PRODUCT = '0198a1f0-0000-7000-8000-000000000001';

    protected function setUp(): void
    {
        $this->maintenance()->setup();
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(5.0), $this->alias());
        $indexer->index(self::product(self::PRODUCT, 'Kurtka puchowa'));
        $indexer->index(self::product('0198a1f0-0000-7000-8000-000000000002', 'Kurtka letnia'));
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }

    public function testEverySearchIsCountedInTheGroupOfItsKindOnly(): void
    {
        $search = new ElasticsearchProductSearch(self::clientFactory()->create(5.0), $this->alias());
        $panel = new ElasticsearchBackofficeProductSource(self::clientFactory()->create(5.0), $this->alias(), new ProductIndexDefinition(0));
        $criteria = new ProductSearchCriteria(1, 24, self::CATEGORY, facetCategoryIds: [self::CATEGORY]);

        // The page and its counting search are two groups, so the server tells the cost of the count; a page the store
        // reads without the count is the page group only.
        self::assertSame(['store-count', 'store-page'], $this->groupsOf(static fn () => $search->search($criteria)));
        self::assertSame(['store-page'], $this->groupsOf(static fn () => $search->search(new ProductSearchCriteria(1, 24, self::CATEGORY, count: false))));
        self::assertSame(['store-facets'], $this->groupsOf(static fn () => $search->facets($criteria)));
        self::assertSame(['store-suggestions'], $this->groupsOf(static fn () => $search->suggest('kurt', 8)));
        self::assertSame(['store-similar'], $this->groupsOf(static fn () => $search->similar(self::PRODUCT, 8)));
        self::assertSame(['panel-products'], $this->groupsOf(static fn () => $panel->count(null, null, null)));
        self::assertSame(['panel-export'], $this->groupsOf(static fn () => $panel->read(null, null, null, false, null, 10)));
        self::assertSame(['index-status'], $this->groupsOf(fn () => new ElasticsearchProductIndexStatus(self::clientFactory()->create(5.0), $this->alias())->indexedVersion(self::PRODUCT)));
        self::assertSame(['subtree'], $this->groupsOf(fn () => new ElasticsearchSubtreeProductIds(self::clientFactory()->create(5.0), $this->alias())->after(CategoryId::fromString(self::CATEGORY), null, 10)));
        // The names of the groups are the fixed set of the enum: nothing of the data becomes a group.
        self::assertSame(array_map(static fn (SearchStatsGroup $g): string => $g->value, SearchStatsGroup::cases()), array_keys($this->queriesByGroup()));
    }

    /**
     * The groups whose count of queries the call raised, sorted.
     *
     * @return list<string>
     */
    private function groupsOf(\Closure $call): array
    {
        $before = $this->queriesByGroup();
        $call();
        $raised = [];
        foreach ($this->queriesByGroup() as $group => $queries) {
            if ($queries > ($before[$group] ?? 0)) {
                $raised[] = $group;
            }
        }
        sort($raised);

        return $raised;
    }

    /**
     * The queries of every statistics group of the index of the alias, sorted by the order of the enum.
     *
     * @return array<string, int>
     */
    private function queriesByGroup(): array
    {
        $response = self::esClient()->indices()->stats(['index' => $this->alias(), 'metric' => 'search', 'groups' => '*']);
        \assert($response instanceof Elasticsearch);
        $groups = self::esValue($response->asArray(), '_all', 'total', 'search', 'groups');
        $queries = [];
        foreach (SearchStatsGroup::cases() as $case) {
            $count = self::esValue($groups, $case->value, 'query_total');
            if (\is_int($count)) {
                $queries[$case->value] = $count;
            }
        }
        foreach (\is_array($groups) ? array_keys($groups) : [] as $name) {
            if (null === SearchStatsGroup::tryFrom((string) $name)) {
                $queries[(string) $name] = 0;
            }
        }

        return $queries;
    }

    private static function product(string $id, string $name): ProductDocument
    {
        return ProductDocumentFactory::createOne([
            'id' => $id,
            'name' => $name,
            'mainCategoryId' => self::CATEGORY,
            'mainCategoryPath' => self::CATEGORY,
            'categoryIds' => [self::CATEGORY],
            'categoryAncestorIds' => [self::CATEGORY],
            'variants' => [new VariantDocument(10000, true, [])],
            'fromGross' => 10000,
        ]);
    }
}
