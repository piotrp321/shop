<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Demo;

use App\Catalog\Application\Port\ProductImageStorage;
use App\Catalog\Application\Port\ProductIndexer;
use App\Catalog\Application\Port\SearchIndexMaintenance;
use App\Catalog\Application\Search\ProductSearchIndexRebuilder;
use App\Catalog\Infrastructure\Demo\DbalCatalogReset;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * CatalogReset on the real services: shop_test (rolled back after the test), the test bucket and test_products.
 */
final class DbalCatalogResetTest extends KernelTestCase
{
    use Factories;

    private Connection $connection;
    private FilesystemOperator $filesystem;
    private ProductImageStorage $storage;
    private ProductIndexer $indexer;
    private ProductSearchIndexRebuilder $rebuilder;
    private SearchIndexMaintenance $maintenance;

    protected function setUp(): void
    {
        $container = self::getContainer();
        self::assertSame('product-images-test', $container->getParameter('app.images_bucket'));
        self::assertSame('test_products', $container->getParameter('app.search.alias'));

        $connection = $container->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $filesystem = $container->get('test.product_images.storage');
        self::assertInstanceOf(FilesystemOperator::class, $filesystem);
        $this->filesystem = $filesystem;
        $storage = $container->get(ProductImageStorage::class);
        self::assertInstanceOf(ProductImageStorage::class, $storage);
        $this->storage = $storage;
        $indexer = $container->get(\App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer::class);
        self::assertInstanceOf(ProductIndexer::class, $indexer);
        $this->indexer = $indexer;
        $rebuilder = $container->get('test.'.ProductSearchIndexRebuilder::class);
        self::assertInstanceOf(ProductSearchIndexRebuilder::class, $rebuilder);
        $this->rebuilder = $rebuilder;
        $maintenance = $container->get(SearchIndexMaintenance::class);
        self::assertInstanceOf(SearchIndexMaintenance::class, $maintenance);
        $this->maintenance = $maintenance;

        $this->maintenance->recreate();
        $this->storage->purge();
    }

    protected function tearDown(): void
    {
        $this->maintenance->recreate();
        $this->storage->purge();
        parent::tearDown();
    }

    public function testRemovesCatalogRowsReindexRunsOutboxEventsJobsStoredImagesAndIndexedDocuments(): void
    {
        $this->saveProductWithAdditionalCategory();
        self::assertSame(2, $this->rowCount('catalog_product_variant'));
        $this->storage->store((string) file_get_contents(__DIR__.'/../../../Fixtures/images/sample.jpg'));
        $this->insertMessage('outbox');
        $this->insertMessage('jobs');
        $this->insertMessage('failed');
        $this->insertMessage('promotions');
        $this->connection->executeStatement('INSERT INTO catalog_category_reindex (id, category_id, next_batch) VALUES (gen_random_uuid(), gen_random_uuid(), 0)');
        self::assertSame(1, $this->rebuilder->rebuild(10)->documents);
        self::assertSame(1, $this->indexer->countDocuments());

        $this->reset()->reset();

        foreach (['catalog_product_category', 'catalog_product_variant', 'catalog_product', 'catalog_category', 'catalog_category_reindex'] as $table) {
            self::assertSame(0, $this->rowCount($table), $table);
        }
        self::assertSame(0, $this->rowCount('messenger_messages', 'outbox'));
        // The batches of the reindexing runs go with the runs.
        self::assertSame(0, $this->rowCount('messenger_messages', 'jobs'));
        // Events that already failed are left for inspection, the queues of other modules for their seeds.
        self::assertSame(1, $this->rowCount('messenger_messages', 'failed'));
        self::assertSame(1, $this->rowCount('messenger_messages', 'promotions'));
        self::assertSame([], $this->filesystem->listContents('', true)->toArray());
        self::assertSame(0, $this->indexer->countDocuments());
    }

    public function testKeepsTheOriginalsWhenAskedToButStillResetsTheRowsAndTheIndex(): void
    {
        $this->saveProductWithAdditionalCategory();
        $key = $this->storage->store((string) file_get_contents(__DIR__.'/../../../Fixtures/images/sample.jpg'));
        self::assertSame(1, $this->rebuilder->rebuild(10)->documents);

        $this->reset()->reset(keepOriginals: true);

        self::assertSame(0, $this->rowCount('catalog_product'));
        self::assertSame(0, $this->indexer->countDocuments(), 'The alias points to a new, empty index.');
        self::assertTrue($this->storage->exists($key));
    }

    public function testTheStaffAvatarsOutliveThePurgeOfTheOriginals(): void
    {
        $avatar = 'avatars/'.str_repeat('a', 64).'.jpg';
        $this->filesystem->write($avatar, 'avatar');
        $original = $this->storage->store((string) file_get_contents(__DIR__.'/../../../Fixtures/images/sample.jpg'));

        try {
            $this->reset()->reset();

            self::assertTrue($this->filesystem->fileExists($avatar));
            self::assertFalse($this->storage->exists($original));
        } finally {
            $this->filesystem->delete($avatar);
        }
    }

    public function testForgetsTheRecordOfTheVerification(): void
    {
        $this->connection->executeStatement('INSERT INTO demo_data_verification (id, full_at, through_at) VALUES (1, now(), now())');

        $this->reset()->reset();

        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM demo_data_verification'));
    }

    public function testResetOfAnEmptyCatalogSucceeds(): void
    {
        $this->reset()->reset();

        self::assertSame(0, $this->rowCount('catalog_product'));
        self::assertSame(0, $this->indexer->countDocuments());
    }

    public function testAnActiveAsynchronousRebuildRefusesTheResetBeforeAnythingIsDeleted(): void
    {
        $this->saveProductWithAdditionalCategory();
        $this->insertMessage('outbox');
        $this->connection->executeStatement(
            "INSERT INTO catalog_search_rebuild_run (id, document_type, status, target_index, previous_index, batch_size, done_batches, documents, started_at, heartbeat_at)
             VALUES (gen_random_uuid(), 'product', 'running', 'test_products_x', 'test_products_y', 500, 0, 0, now(), now())",
        );

        try {
            $this->reset()->reset();
            self::fail('Expected the refusal of the reset.');
        } catch (\App\Catalog\Application\Search\SearchIndexError) {
        }

        self::assertSame(1, $this->rowCount('catalog_product'), 'the catalog is kept');
        self::assertSame(1, $this->rowCount('messenger_messages', 'outbox'));
    }

    private function reset(): DbalCatalogReset
    {
        return new DbalCatalogReset($this->connection, $this->storage, $this->rebuilder);
    }

    private function saveProductWithAdditionalCategory(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $main = CategoryFactory::createOne();
        $extra = CategoryFactory::createOne();
        $categories = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $categories->save($main);
        $categories->save($extra);
        new DoctrineProductRepository($entityManager)->save(
            ProductFactory::createOne([
                'mainCategory' => $main,
                'additionalCategories' => [$extra],
                'variantAxes' => ['Rozmiar'],
                'variants' => [['id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'values' => ['S']], ['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'values' => ['M']]],
            ]),
            null,
            null,
            new \DateTimeImmutable(),
        );
        $entityManager->flush();
    }

    private function insertMessage(string $queue): void
    {
        $this->connection->executeStatement(
            'INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES (:body, :headers, :queue, NOW(), NOW())',
            ['body' => '{}', 'headers' => '{}', 'queue' => $queue],
        );
    }

    private function rowCount(string $table, ?string $queue = null): int
    {
        $count = null === $queue
            ? $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table)
            : $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE queue_name = ?', [$queue]);
        \assert(\is_int($count));

        return $count;
    }
}
