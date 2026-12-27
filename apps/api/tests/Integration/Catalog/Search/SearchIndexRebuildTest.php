<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Cart\Infrastructure\Catalog\QueryBusProductOfferFacts;
use App\Catalog\Application\Port\ProductSearchSource;
use App\Catalog\Application\Port\SearchIndexMaintenance;
use App\Catalog\Application\Port\SearchIndexRebuildLock;
use App\Catalog\Application\Port\SearchRebuildBatches;
use App\Catalog\Application\Port\SearchRebuildRuns;
use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Catalog\Application\Search\AsyncProductSearchIndexRebuild;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ProductSearchIndexRebuilder;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresSearchIndexRebuildLock;
use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use App\Catalog\Infrastructure\Search\ElasticsearchErrorClassifier;
use App\Catalog\Infrastructure\Search\ElasticsearchSearchIndexMaintenance;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Catalog\Infrastructure\SystemClock;
use App\Catalog\UI\Console\ReindexCommand;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Factory\VariantPriceRecordFactory;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Support\InMemory\InMemoryProductOfferFacts;
use App\Tests\Support\InMemory\InMemoryProductRatings;
use App\Tests\Support\InMemory\SpyStorefrontCatalogCache;
use App\Tests\Support\Search\ResponseDroppingHttpClient;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Symfony\Bundle\FrameworkBundle\Console\Application as FrameworkApplication;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * catalog:reindex on the real test_products alias, with products in shop_test (rolled back after each test).
 */
final class SearchIndexRebuildTest extends KernelTestCase
{
    use Factories;

    private SearchIndexMaintenance $maintenance;
    private Connection $connection;
    private string $alias;
    private SpyStorefrontCatalogCache $storefront;

    protected function setUp(): void
    {
        $this->storefront = new SpyStorefrontCatalogCache();
        self::getContainer()->set(StorefrontCatalogCache::class, $this->storefront);
        $container = self::getContainer();
        $maintenance = $container->get(SearchIndexMaintenance::class);
        self::assertInstanceOf(SearchIndexMaintenance::class, $maintenance);
        $this->maintenance = $maintenance;
        $connection = $container->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $alias = $container->getParameter('app.search.alias');
        self::assertSame('test_products', $alias);
        $this->alias = $alias;

        // Every test starts from (and leaves behind) a fresh alias on an empty index.
        $this->maintenance->recreate();
    }

    protected function tearDown(): void
    {
        $this->maintenance->recreate();
        parent::tearDown();
    }

    public function testRebuildsInBatchesAndSwitchesTheAlias(): void
    {
        $ids = $this->createProducts(7);
        $previous = $this->maintenance->activeIndex();
        $before = ProductIndexing::version(new \DateTimeImmutable());

        $tester = $this->reindexCommand();
        self::assertSame(Command::SUCCESS, $tester->execute(['--batch-size' => '3']), $tester->getDisplay());

        $current = $this->maintenance->activeIndex();
        self::assertNotSame($previous, $current);
        self::assertFalse($this->indexExists($previous), 'The previous index was not deleted.');
        self::assertSame([$current], $this->aliasTargetsOf('test_products-published'), 'The published alias moved with the alias.');
        self::assertSame(1, $this->storefront->invalidations, 'The pages read from the previous index were not dropped.');
        $versions = $this->indexedVersions();
        self::assertSame($ids, array_keys($versions));
        // One version per batch: the time taken before its reads.
        self::assertCount(3, array_unique($versions));
        foreach ($versions as $version) {
            self::assertGreaterThanOrEqual($before, $version);
        }
        self::assertStringContainsString($current, $tester->getDisplay());
    }

    public function testARebuildReplacesAnIndexWithAnotherNumberOfShardsWithAnIndexOfTheShardsOfTheDefinition(): void
    {
        $this->createProducts(2);
        $old = $this->maintenance->activeIndex();
        $body = new ProductIndexDefinition(0)->body();
        $body['settings']['number_of_shards'] = 1;
        $several = $this->alias.'_20260101000000000_aaaaaa';
        $this->client()->indices()->create(['index' => $several, 'body' => $body]);
        $this->client()->indices()->updateAliases(['body' => ['actions' => [
            ['remove' => ['index' => $old, 'alias' => $this->alias]],
            ['add' => ['index' => $several, 'alias' => $this->alias]],
        ]]]);
        self::assertSame($several, $this->maintenance->activeIndex());

        $tester = $this->reindexCommand();
        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        $current = $this->maintenance->activeIndex();
        self::assertNotSame($several, $current);
        self::assertSame((string) ProductIndexDefinition::SHARDS, $this->numberOfShards($current));
    }

    public function testTheRebuiltDocumentsCarryTheOfferFacts(): void
    {
        $this->createProducts(2);
        $entityManager = $this->entityManager();
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        $variantId = (string) Uuid::v4();
        $product = ProductFactory::createOne(['mainCategory' => $category, 'variants' => [['id' => $variantId, 'values' => []]]]);
        new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable());
        VariantPriceRecordFactory::store($entityManager, ['variantId' => $variantId, 'gross' => 12_900]);
        StockFixture::stock($entityManager->getConnection(), 2, variantId: $variantId);

        self::assertSame(Command::SUCCESS, $this->reindexCommand()->execute([]));

        $source = $this->indexedSource($product->id()->toString());
        self::assertSame(12_900, $source['from_gross']);
        self::assertSame([['gross' => 12_900, 'purchasable' => true, 'options' => [], 'axes' => []]], $source['variants']);
    }

    public function testTheRebuildIndexesDraftsAsDraftDocuments(): void
    {
        $entityManager = $this->entityManager();
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        $draft = ProductFactory::createOne(['mainCategory' => $category, 'status' => ProductStatus::Draft]);
        $published = ProductFactory::createOne(['mainCategory' => $category]);
        new DoctrineProductRepository($entityManager)->save($draft, null, null, new \DateTimeImmutable());
        new DoctrineProductRepository($entityManager)->save($published, null, null, new \DateTimeImmutable());

        self::assertSame(Command::SUCCESS, $this->reindexCommand()->execute([]));

        self::assertSame('draft', $this->indexedSource($draft->id()->toString())['status']);
        self::assertSame('published', $this->indexedSource($published->id()->toString())['status']);
    }

    public function testAFailureOfTheOfferFactsStopsTheRebuildAndKeepsTheAlias(): void
    {
        $this->createProducts(2);
        $previous = $this->maintenance->activeIndex();
        $indexesBefore = $this->aliasIndexes();
        $offers = new InMemoryProductOfferFacts();
        $offers->failure = new OfferFactsUnavailable('Reading the product offers failed: connection lost.');
        self::getContainer()->set(QueryBusProductOfferFacts::class, $offers);

        $tester = $this->reindexCommand();
        self::assertSame(Command::FAILURE, $tester->execute([]));

        self::assertStringContainsString('connection lost', $tester->getDisplay());
        self::assertSame($previous, $this->maintenance->activeIndex());
        self::assertSame($indexesBefore, $this->aliasIndexes());
    }

    public function testRebuildWhileAnotherProcessHoldsTheLockExitsWithOneAndChangesNothing(): void
    {
        $this->createProducts(2);
        $previous = $this->maintenance->activeIndex();
        $indexesBefore = $this->aliasIndexes();
        $holder = $this->independentConnection();
        self::assertTrue(new PostgresSearchIndexRebuildLock($holder, $this->alias)->tryAcquire());

        try {
            $tester = $this->reindexCommand();
            self::assertSame(Command::FAILURE, $tester->execute([]));
        } finally {
            $holder->close();
        }

        self::assertSame($previous, $this->maintenance->activeIndex());
        self::assertSame($indexesBefore, $this->aliasIndexes());
        self::assertSame([], $this->indexedVersions());
    }

    public function testUnknownAliasStateExitsWithTwoNamesBothIndexesAndDeletesNothing(): void
    {
        $this->createProducts(2);
        $previous = $this->maintenance->activeIndex();
        $factory = $this->clientFactory();
        // The alias switch is executed, its response is lost and the cluster stays unreachable afterwards.
        $client = $factory->createWith(ResponseDroppingHttpClient::aliasSwitches($factory->httpClient(30.0), dropEverythingAfter: true));
        $tester = $this->reindexCommandOver(new ElasticsearchSearchIndexMaintenance($client, $client, new ProductIndexDefinition(0), $this->alias));

        self::assertSame(2, $tester->execute([]));

        $current = $this->maintenance->activeIndex();
        self::assertNotSame($previous, $current);
        self::assertTrue($this->indexExists($previous), 'An index the alias might point to was deleted.');
        self::assertStringContainsString($previous, $tester->getDisplay());
        self::assertStringContainsString($current, $tester->getDisplay());
        self::assertStringContainsString('storefront:cache:purge-all', $tester->getDisplay());
        // The lock is free again: the next rebuild runs.
        self::assertSame(Command::SUCCESS, $this->reindexCommand()->execute([]));
    }

    public function testARebuildSurvivesTransientWriteFailuresAndFillsTheNewIndexWithoutRefreshing(): void
    {
        $ids = $this->createProducts(7);
        $previous = $this->maintenance->activeIndex();
        // Batches of 3: all four faults hit the first batch: a rejected item (3 documents, then 1), an overloaded
        // cluster (503), a timeout and a rejected item (429); the fifth attempt succeeds.
        $http = $this->faultyBulks([['transient' => [1]], 'unavailable', 'timeout', ['transient' => [0, 2]]]);
        $refreshIntervals = [];
        $http->onBulk = function () use (&$refreshIntervals, $previous): void {
            $filled = array_values(array_diff($this->aliasIndexes(), [$previous]));
            self::assertCount(1, $filled);
            $refreshIntervals[] = $this->refreshInterval($filled[0]);
        };

        $tester = $this->reindexCommandWith($http);
        self::assertSame(Command::SUCCESS, $tester->execute(['--batch-size' => '3']), $tester->getDisplay());

        self::assertSame(array_fill(0, $http->bulkRequests, '-1'), $refreshIntervals);
        self::assertGreaterThan(3, $http->bulkRequests);
        self::assertSame($ids, array_keys($this->indexedVersions()));
        self::assertSame('1s', $this->refreshInterval($this->maintenance->activeIndex()), 'The refresh interval of the configuration was not set.');
        self::assertFalse($this->indexExists($previous));
    }

    public function testARebuildThatKeepsFailingTransientlyDiscardsTheNewIndexAndKeepsTheAlias(): void
    {
        $this->createProducts(4);
        $previous = $this->maintenance->activeIndex();
        $indexesBefore = $this->aliasIndexes();
        $http = $this->faultyBulks(array_fill(0, 5, 'unavailable'));

        $tester = $this->reindexCommandWith($http);
        self::assertSame(Command::FAILURE, $tester->execute([]));

        self::assertSame(5, $http->bulkRequests);
        self::assertSame($previous, $this->maintenance->activeIndex());
        self::assertSame($indexesBefore, $this->aliasIndexes());
    }

    public function testARebuildWithAPermanentItemErrorDiscardsTheNewIndexWithTheRebuildAliasAndKeepsTheAlias(): void
    {
        $this->createProducts(4);
        $previous = $this->maintenance->activeIndex();
        $indexesBefore = $this->aliasIndexes();
        $http = $this->faultyBulks([['permanent' => [2]]]);
        $rebuildTargets = [];
        $http->onBulk = function () use (&$rebuildTargets): void {
            $rebuildTargets[] = $this->rebuildAliasTargets();
        };

        $tester = $this->reindexCommandWith($http);
        self::assertSame(Command::FAILURE, $tester->execute([]));

        self::assertSame(1, $http->bulkRequests);
        self::assertSame($previous, $this->maintenance->activeIndex());
        self::assertSame($indexesBefore, $this->aliasIndexes());
        // While filling, the rebuild alias was on the new index; it went with the index.
        self::assertCount(1, $rebuildTargets[0]);
        self::assertNotContains($previous, $rebuildTargets[0]);
        self::assertSame([], $this->rebuildAliasTargets());
    }

    public function testARebuildFirstTakesTheRebuildAliasOffAnIndexLeftByACrashedRebuild(): void
    {
        $ids = $this->createProducts(4);
        $previous = $this->maintenance->activeIndex();
        // A rebuild that crashed after creating its index: the index keeps the rebuild alias.
        $orphan = $this->maintenance->createIndex();
        $http = $this->faultyBulks([]);
        $rebuildTargets = [];
        $http->onBulk = function () use (&$rebuildTargets): void {
            $rebuildTargets[] = $this->rebuildAliasTargets();
        };

        $tester = $this->reindexCommandWith($http);
        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        $current = $this->maintenance->activeIndex();
        self::assertNotSame($previous, $current);
        self::assertSame([[$current]], $rebuildTargets);
        self::assertNotSame($orphan, $current);
        self::assertTrue($this->indexExists($orphan), 'The orphaned index was deleted.');
        self::assertSame([], $this->rebuildAliasTargets(), 'The switch did not take the rebuild alias off.');
        self::assertSame($ids, array_keys($this->indexedVersions()));
    }

    public function testInvalidBatchSizeExitsWithOne(): void
    {
        $previous = $this->maintenance->activeIndex();

        self::assertSame(Command::FAILURE, $this->reindexCommand()->execute(['--batch-size' => '0']));

        self::assertSame($previous, $this->maintenance->activeIndex());
    }

    public function testResetSwitchesTheAliasToAnEmptyIndex(): void
    {
        $this->createProducts(2);
        self::assertSame(Command::SUCCESS, $this->reindexCommand()->execute([]));
        $previous = $this->maintenance->activeIndex();
        $rebuilder = self::getContainer()->get(ProductSearchIndexRebuilder::class);
        self::assertInstanceOf(ProductSearchIndexRebuilder::class, $rebuilder);

        $rebuilder->reset();

        self::assertNotSame($previous, $this->maintenance->activeIndex());
        self::assertFalse($this->indexExists($previous));
        self::assertSame([], $this->indexedVersions());
    }

    /**
     * @return list<string> the product ids, sorted
     */
    private function createProducts(int $count): array
    {
        $entityManager = $this->entityManager();
        $categories = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $products = new DoctrineProductRepository($entityManager);
        $category = CategoryFactory::createOne();
        $categories->save($category);

        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $product = ProductFactory::createOne(['mainCategory' => $category]);
            $products->save($product, null, null, new \DateTimeImmutable());
            $ids[] = $product->id()->toString();
        }
        sort($ids);

        return $ids;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    /**
     * @return array<mixed>
     */
    private function indexedSource(string $id): array
    {
        $response = $this->client()->get(['index' => $this->alias, 'id' => $id]);
        \assert($response instanceof Elasticsearch);
        $source = $response['_source'];
        self::assertIsArray($source);

        return $source;
    }

    /**
     * @return array<string, int> document id => version (both the document field and the Elasticsearch version)
     */
    private function indexedVersions(): array
    {
        $client = $this->client();
        $client->indices()->refresh(['index' => $this->alias]);
        $response = $client->search(['index' => $this->alias, 'body' => ['size' => 100, 'version' => true, 'sort' => [['id' => 'asc']]]]);
        \assert($response instanceof Elasticsearch);
        $result = $response->asArray()['hits'] ?? null;
        \assert(\is_array($result) && \is_array($result['hits']));
        $hits = $result['hits'];

        $versions = [];
        foreach ($hits as $hit) {
            \assert(\is_array($hit) && \is_string($hit['_id']) && \is_array($hit['_source']));
            self::assertSame($hit['_version'], $hit['_source']['version']);
            \assert(\is_int($hit['_version']));
            $versions[$hit['_id']] = $hit['_version'];
        }

        return $versions;
    }

    /**
     * @return list<string>
     */
    private function aliasIndexes(): array
    {
        $response = $this->client()->cat()->indices(['index' => $this->alias.'_*', 'h' => 'index', 'format' => 'json']);
        \assert($response instanceof Elasticsearch);
        $names = array_map(static fn (mixed $row): string => \is_array($row) && \is_string($row['index']) ? $row['index'] : '', $response->asArray());
        sort($names);

        return $names;
    }

    /**
     * @return list<string> the indexes the rebuild alias (<alias>-rebuild) points to, sorted
     */
    private function rebuildAliasTargets(): array
    {
        $client = $this->client();
        $response = ElasticsearchErrorClassifier::request('read alias', fn () => $client->indices()->getAlias(['name' => $this->alias.'-rebuild']), [404]);
        if (404 === $response->getStatusCode()) {
            return [];
        }
        $targets = array_map(strval(...), array_keys($response->asArray()));
        sort($targets);

        return $targets;
    }

    /**
     * @return list<string> the indexes the alias points to
     */
    private function aliasTargetsOf(string $alias): array
    {
        $response = $this->client()->indices()->getAlias(['name' => $alias]);
        \assert($response instanceof Elasticsearch);

        return array_map(strval(...), array_keys($response->asArray()));
    }

    private function indexExists(string $index): bool
    {
        $response = $this->client()->indices()->exists(['index' => $index]);
        \assert($response instanceof Elasticsearch);

        return $response->asBool();
    }

    private function reindexCommand(): CommandTester
    {
        self::assertNotNull(self::$kernel);

        return new CommandTester(new FrameworkApplication(self::$kernel)->find('catalog:reindex'));
    }

    /**
     * @param list<'unavailable'|'timeout'|array{transient?: list<int>, permanent?: list<int>}> $script
     */
    private function faultyBulks(array $script): ScriptedBulkFaultsHttpClient
    {
        return new ScriptedBulkFaultsHttpClient($this->clientFactory()->httpClient(30.0), $script);
    }

    private function reindexCommandWith(ScriptedBulkFaultsHttpClient $bulkTransport): CommandTester
    {
        $factory = $this->clientFactory();

        return $this->reindexCommandOver(new ElasticsearchSearchIndexMaintenance(
            $factory->create(2.0),
            $factory->createWith($bulkTransport),
            new ProductIndexDefinition(0),
            $this->alias,
            static function (int $milliseconds): void {
            },
        ));
    }

    private function reindexCommandOver(ElasticsearchSearchIndexMaintenance $maintenance): CommandTester
    {
        $lock = self::getContainer()->get(SearchIndexRebuildLock::class);
        self::assertInstanceOf(SearchIndexRebuildLock::class, $lock);
        $source = self::getContainer()->get(ProductSearchSource::class);
        self::assertInstanceOf(ProductSearchSource::class, $source);
        $queryBus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $queryBus);
        $application = new Application();
        $runs = self::getContainer()->get(SearchRebuildRuns::class);
        self::assertInstanceOf(SearchRebuildRuns::class, $runs);
        $batches = self::getContainer()->get(SearchRebuildBatches::class);
        self::assertInstanceOf(SearchRebuildBatches::class, $batches);
        $application->addCommand(new ReindexCommand(
            new ProductSearchIndexRebuilder($source, $maintenance, $lock, new ProductDocumentBuilder(), new QueryBusProductOfferFacts($queryBus), new SystemClock(), new InMemoryProductRatings()),
            new AsyncProductSearchIndexRebuild($lock, $maintenance, $runs, $source, $batches, new SystemClock()),
            $runs,
            $maintenance,
            new SystemClock(),
            $this->storefront,
            500,
        ));

        return new CommandTester($application->find('catalog:reindex'));
    }

    private function numberOfShards(string $index): mixed
    {
        $response = $this->client()->indices()->getSettings(['index' => $index, 'name' => 'index.number_of_shards']);
        \assert($response instanceof Elasticsearch);
        $settings = $response->asArray();
        \assert(\is_array($settings[$index]) && \is_array($settings[$index]['settings']) && \is_array($settings[$index]['settings']['index']));

        return $settings[$index]['settings']['index']['number_of_shards'] ?? null;
    }

    /**
     * @return string|null the explicitly set index.refresh_interval, null when it is not set (the default applies)
     */
    private function refreshInterval(string $index): ?string
    {
        $response = $this->client()->indices()->getSettings(['index' => $index]);
        \assert($response instanceof Elasticsearch);
        $settings = $response->asArray();
        \assert(\is_array($settings[$index]) && \is_array($settings[$index]['settings']) && \is_array($settings[$index]['settings']['index']));
        $value = $settings[$index]['settings']['index']['refresh_interval'] ?? null;
        \assert(null === $value || \is_string($value));

        return $value;
    }

    private function independentConnection(): Connection
    {
        // A plain DBAL configuration, so the DAMA static connection driver is not applied.
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->connection->getParams();

        return DriverManager::getConnection($params, new DbalConfiguration());
    }

    private function clientFactory(): ElasticsearchClientFactory
    {
        $factory = self::getContainer()->get(ElasticsearchClientFactory::class);
        self::assertInstanceOf(ElasticsearchClientFactory::class, $factory);

        return $factory;
    }

    private function client(): Client
    {
        return $this->clientFactory()->create(30.0);
    }
}
