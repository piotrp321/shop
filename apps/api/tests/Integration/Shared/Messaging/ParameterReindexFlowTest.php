<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Messaging;

use App\Catalog\Application\Command\AddFilterableParameter;
use App\Catalog\Application\Command\RemoveFilterableParameter;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
use App\Catalog\Infrastructure\Search\ElasticsearchSubtreeProductIds;
use App\Catalog\Infrastructure\SystemClock;
use App\Shared\Infrastructure\Http\Cache\HttpStorefrontCache;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Integration\Catalog\Search\UsesTemporarySearchAlias;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * The chain of batches of a change of the list of filterable parameters on real infrastructure: the command of the
 * panel (command.bus; the list, the run and its first batch in one transaction) -> the batches on the Doctrine
 * transport `jobs` -> Elasticsearch (a temporary alias). The documents of the products with the parameter get its token
 * (the listing filters by it), and lose it when the parameter leaves the list; the products without it stay as they
 * were; the catalog of the store is invalidated once, when the run ends. The store's cache is a spy.
 */
final class ParameterReindexFlowTest extends MessagingKernelTestCase
{
    use Factories;
    use UsesTemporarySearchAlias;

    /** @var array<string, string> name => product id */
    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->maintenance()->setup();
        $container = self::getContainer();
        $container->set(ElasticsearchProductIndexer::class, new ElasticsearchProductIndexer(self::clientFactory()->create(2.0), $this->alias()));
        $container->set(ElasticsearchSubtreeProductIds::class, new ElasticsearchSubtreeProductIds(self::clientFactory()->create(2.0), $this->alias()));
        $container->set(HttpStorefrontCache::class, new SpyStorefrontCache());
        $this->connection()->executeStatement('DELETE FROM catalog_filterable_parameter');
        $this->connection()->executeStatement('DELETE FROM catalog_category_reindex');

        $category = CategoryFactory::createOne(['name' => 'Odzież']);
        new DoctrineCategoryRepository($this->entityManager(), new SystemClock())->save($category);
        $this->product('leather', $category, [['name' => 'Materiał', 'value' => 'skóra']]);
        $this->product('linen, name in capitals', $category, [['name' => 'MATERIAŁ', 'value' => 'len']]);
        $this->product('country only', $category, [['name' => 'Kraj', 'value' => 'Polska']]);
        $this->product('no parameters', $category, []);
        $this->entityManager()->flush();

        $indexing = $container->get(ProductIndexing::class);
        self::assertInstanceOf(ProductIndexing::class, $indexing);
        foreach ($this->products as $productId) {
            $indexing->reindex($productId);
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }

    protected function tearDown(): void
    {
        // The runs of the other flow tests count the rows of the table.
        $this->connection()->executeStatement('DELETE FROM catalog_category_reindex');
        $this->connection()->executeStatement('DELETE FROM catalog_filterable_parameter');
        parent::tearDown();
    }

    public function testAddingAParameterGivesItsTokenToTheProductsThatHaveItAndRemovingItTakesItAway(): void
    {
        self::assertSame([], $this->listedBy('Materiał', 'skóra'), 'before: the parameter is not on the list');

        $this->dispatch(new AddFilterableParameter('Materiał'));
        $batches = $this->runTheChain();

        self::assertSame(2, $batches, 'the batch of the products with the parameter and the empty one');
        self::assertSame(['leather'], $this->listedBy('Materiał', 'skóra'));
        // The name of a product is compared by the key, not as written.
        self::assertSame(['linen, name in capitals'], $this->listedBy('Materiał', 'len'));
        self::assertSame([], $this->listedBy('Kraj', 'Polska'), 'a parameter that was not added stays out');
        $this->assertTheRunFinishedAndTheCatalogInvalidatedOnce(1);

        $this->dispatch(new RemoveFilterableParameter('Materiał'));
        $this->runTheChain();

        self::assertSame([], $this->listedBy('Materiał', 'skóra'));
        self::assertSame([], $this->listedBy('Materiał', 'len'));
        self::assertSame(2, $this->connection()->fetchOne('SELECT count(*) FROM catalog_category_reindex WHERE finished_at IS NOT NULL'));
        self::assertSame(['tags:catalog', 'tags:catalog'], $this->cache()->calls);
    }

    private function assertTheRunFinishedAndTheCatalogInvalidatedOnce(int $runs): void
    {
        self::assertSame(0, $this->rows('jobs'));
        $rows = $this->connection()->fetchAllAssociative('SELECT parameter_key, category_id, finished_at FROM catalog_category_reindex');
        self::assertCount($runs, $rows);
        self::assertSame('materiał', $rows[0]['parameter_key']);
        self::assertNull($rows[0]['category_id']);
        self::assertNotNull($rows[0]['finished_at']);
        self::assertSame(['tags:catalog'], $this->cache()->calls);
    }

    /**
     * @return list<string> the names of the products the listing returns for the parameter value
     */
    private function listedBy(string $parameter, string $value): array
    {
        $search = new ElasticsearchProductSearch(self::clientFactory()->create(5.0), $this->alias());
        $names = array_map(static fn ($document): string => $document->name, $search->search(new ProductSearchCriteria(1, 24, parameters: [$parameter => [$value]]))->items);
        sort($names);

        return $names;
    }

    private function runTheChain(): int
    {
        $batches = 0;
        while ($this->rows('jobs') > 0 && $batches < 10) {
            $this->consume('jobs');
            ++$batches;
            self::assertSame(0, $this->rows('failed'));
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        return $batches;
    }

    private function dispatch(object $command): void
    {
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch($command);
    }

    /**
     * @param list<array{name: string, value: string}> $parameters
     */
    private function product(string $name, object $category, array $parameters): void
    {
        $product = ProductFactory::createOne(['name' => $name, 'mainCategory' => $category, 'parameters' => $parameters]);
        new DoctrineProductRepository($this->entityManager())->save($product, null, null, new \DateTimeImmutable());
        $this->products[$name] = $product->id()->toString();
    }

    private function cache(): SpyStorefrontCache
    {
        $cache = self::getContainer()->get(HttpStorefrontCache::class);
        self::assertInstanceOf(SpyStorefrontCache::class, $cache);

        return $cache;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
