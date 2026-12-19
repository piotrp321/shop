<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Concurrency;

use App\Catalog\Application\Command\ReindexCategoryBatch;
use App\Catalog\Application\Command\SettleCategoryReindexBatch;
use App\Catalog\Application\Port\SearchIndexMaintenance;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use App\Kernel;
use App\Shared\Infrastructure\Http\Cache\HttpStorefrontCache;
use App\Tests\Integration\Inventory\Concurrency\ConcurrentCommands;
use App\Tests\Integration\Inventory\Concurrency\Outcome;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Uid\Uuid;

/**
 * Criterion 2 of ADMIN-FEATURES-11 for the fan-out of a run: every delivery is a process of its own on its own
 * connection (ConcurrentCommands, the `test_messaging` kernel), handled as a worker does. The lock of the run makes the
 * last step (which sets the total) and the settlements of the batches (which the workers of `indexing` send) complete
 * the run exactly once, whatever commits last; a batch is counted once however often it is delivered; a delivery after
 * the run finished changes nothing. The subtree is 3 products in `test_products` (batches of 2 in the tests); every
 * committed row is deleted after the test and the index recreated.
 */
final class CategoryReindexConcurrencyTest extends KernelTestCase
{
    private const int ROUNDS = 5;
    private const string MESSAGING = 'test_messaging';

    private Connection $control;
    private string $category;
    /** @var list<string> sorted */
    private array $products = [];
    /** @var list<string> */
    private array $runs = [];

    protected function setUp(): void
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
        $this->control->executeStatement("SET lock_timeout = '10s'");
        // The cache of the messaging kernel is warm before the participants boot it at once.
        $messaging = new Kernel(self::MESSAGING, false);
        $messaging->boot();
        $messaging->shutdown();

        $this->maintenance()->recreate();
        $this->category = Uuid::v7()->toRfc4122();
        $this->control->executeStatement('INSERT INTO catalog_category (id, name, slug, path) VALUES (?, ?, ?, ?)', [$this->category, 'Współbieżność', 'wspolbieznosc-'.substr($this->category, -12), '/'.$this->category.'/']);
        for ($i = 0; $i < 3; ++$i) {
            $productId = Uuid::v7()->toRfc4122();
            $this->control->executeStatement(
                "INSERT INTO catalog_product (id, name, short_description, tax_class, images, variant_axes, primary_category_id, version, status, updated_at) VALUES (?, 'Produkt', '', 'standard', '[]', '[]', ?, 1, 'published', now())",
                [$productId, $this->category],
            );
            $this->products[] = $productId;
        }
        sort($this->products);
        $indexing = self::getContainer()->get(ProductIndexing::class);
        \assert($indexing instanceof ProductIndexing);
        foreach ($this->products as $productId) {
            $indexing->reindex($productId);
        }
        $factory = self::getContainer()->get('test.'.ElasticsearchClientFactory::class);
        \assert($factory instanceof ElasticsearchClientFactory);
        $alias = self::getContainer()->getParameter('app.search.alias');
        self::assertSame('test_products', $alias);
        $factory->create(30.0)->indices()->refresh(['index' => $alias]);
    }

    protected function tearDown(): void
    {
        if ([] !== $this->runs) {
            foreach ($this->runs as $runId) {
                $this->control->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'jobs' AND position(? IN body) > 0", [$runId]);
            }
            $this->control->executeStatement('DELETE FROM catalog_category_reindex WHERE id IN (?)', [$this->runs], [ArrayParameterType::STRING]);
        }
        if ([] !== $this->products) {
            $this->control->executeStatement('DELETE FROM catalog_product WHERE id IN (?)', [$this->products], [ArrayParameterType::STRING]);
        }
        $this->control->executeStatement('DELETE FROM catalog_category WHERE id = ?', [$this->category]);
        $this->control->close();
        $this->maintenance()->recreate();
        parent::tearDown();
    }

    public function testTheLastStepAndTheSettlementsOfItsBatchesCompleteTheRunOnce(): void
    {
        for ($round = 0; $round < self::ROUNDS; ++$round) {
            $runId = $this->reindexRun(null, 0, false);

            // The step (3 products, so the last one, in 2 batches) sets the total while the workers of `indexing`
            // count the batches: whichever commits last completes the run, and only one of them does.
            $outcomes = ConcurrentCommands::run($this->control, [
                self::step($runId),
                self::settlement($runId, 0),
                self::settlement($runId, 1),
            ], self::MESSAGING);

            $message = 'Round '.$round.': '.json_encode($outcomes, \JSON_THROW_ON_ERROR);
            self::assertSame([Outcome::SUCCESS, Outcome::SUCCESS, Outcome::SUCCESS], array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $message);
            $row = $this->runRow($runId);
            self::assertNotNull($row['finished_at'], $message.': the run is finished');
            self::assertSame(2, $row['total_batches'], $message);
            self::assertSame(2, $row['done_batches'], $message);
            self::assertSame(2, $this->control->fetchOne('SELECT count(*) FROM catalog_category_reindex_batch WHERE run_id = ?', [$runId]), $message);
            self::assertSame(0, $this->batchMessages($runId), $message.': no next step');
        }
    }

    public function testTwoDeliveriesOfTheSameStepAndOfTheSameBatchCountEachBatchOnce(): void
    {
        for ($round = 0; $round < self::ROUNDS; ++$round) {
            $runId = $this->reindexRun(null, 0, false);

            $outcomes = ConcurrentCommands::run($this->control, [
                self::step($runId),
                self::step($runId),
                self::settlement($runId, 0),
                self::settlement($runId, 0),
            ], self::MESSAGING);

            $message = 'Round '.$round.': '.json_encode($outcomes, \JSON_THROW_ON_ERROR);
            self::assertSame([Outcome::SUCCESS, Outcome::SUCCESS, Outcome::SUCCESS, Outcome::SUCCESS], array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $message);
            $row = $this->runRow($runId);
            self::assertSame(2, $row['total_batches'], $message);
            self::assertSame(1, $row['done_batches'], $message.': batch 0 counted once, batch 1 not yet delivered');
            self::assertNull($row['finished_at'], $message);
        }
    }

    public function testADeliveryAfterTheRunFinishedChangesNothing(): void
    {
        $runId = $this->reindexRun($this->products[2], 2, true);
        $before = $this->runRow($runId);

        $outcomes = ConcurrentCommands::run($this->control, [self::step($runId, 2), self::settlement($runId, 1)], self::MESSAGING);

        self::assertSame([Outcome::SUCCESS, Outcome::SUCCESS], array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes));
        self::assertSame($before, $this->runRow($runId));
        self::assertSame(0, $this->batchMessages($runId));
    }

    private function reindexRun(?string $cursor, int $nextBatch, bool $finished): string
    {
        $runId = Uuid::v7()->toRfc4122();
        $this->control->executeStatement(
            'INSERT INTO catalog_category_reindex (id, category_id, cursor, next_batch, finished_at) VALUES (?, ?, ?, ?, '.($finished ? 'now()' : 'NULL').')',
            [$runId, $this->category, $cursor, $nextBatch],
        );
        $this->runs[] = $runId;

        return $runId;
    }

    private static function step(string $runId, int $batch = 0): \Closure
    {
        return static function (ContainerInterface $container) use ($runId, $batch): mixed {
            self::spyOnTheCache($container);

            return self::bus($container)->dispatch(new Envelope(new ReindexCategoryBatch($runId, $batch), [new ReceivedStamp('jobs')]))->last(HandledStamp::class)?->getResult();
        };
    }

    private static function settlement(string $runId, int $batch): \Closure
    {
        return static function (ContainerInterface $container) use ($runId, $batch): mixed {
            self::spyOnTheCache($container);

            return self::bus($container)->dispatch(new SettleCategoryReindexBatch($runId, $batch))->last(HandledStamp::class)?->getResult();
        };
    }

    /** The participant has no Varnish: the completion of the run purges a spy. */
    private static function spyOnTheCache(ContainerInterface $container): void
    {
        $container->set(HttpStorefrontCache::class, new SpyStorefrontCache());
    }

    private static function bus(ContainerInterface $container): MessageBusInterface
    {
        $bus = $container->get('command.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus;
    }

    /**
     * @return array<string, mixed>
     */
    private function runRow(string $runId): array
    {
        $row = $this->control->fetchAssociative('SELECT cursor, next_batch, finished_at, total_batches, done_batches FROM catalog_category_reindex WHERE id = ?', [$runId]);
        self::assertIsArray($row);

        return $row;
    }

    private function batchMessages(string $runId): int
    {
        $count = $this->control->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'jobs' AND position(? IN body) > 0", [$runId]);
        self::assertIsInt($count);

        return $count;
    }

    private function maintenance(): SearchIndexMaintenance
    {
        $maintenance = self::getContainer()->get(SearchIndexMaintenance::class);
        \assert($maintenance instanceof SearchIndexMaintenance);

        return $maintenance;
    }
}
