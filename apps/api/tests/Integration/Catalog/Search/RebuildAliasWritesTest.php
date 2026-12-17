<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Port\SearchIndexRebuildLock;
use App\Catalog\Application\Search\ActivationResult;
use App\Catalog\Application\Search\IndexOutcome;
use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ProductSearchIndexRebuilder;
use App\Catalog\Application\Search\ProductSearchSnapshot;
use App\Catalog\Application\Search\ReindexOutcome;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Infrastructure\Search\ElasticsearchErrorClassifier;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Support\InMemory\CallbackProductSearchSource;
use App\Tests\Support\InMemory\FixedCatalogClock;
use App\Tests\Support\InMemory\InMemoryProductOfferFacts;
use App\Tests\Support\InMemory\InMemoryProductRatings;
use Elastic\Elasticsearch\Response\Elasticsearch;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Single writes while the index is rebuilt (W19a, spec "Zapisy w trakcie przebudowy (W19a, M5)"), on the real
 * Elasticsearch: the rebuild (ProductSearchIndexRebuilder over the real maintenance) and the single writes
 * (ProductIndexing over the real indexer) read the same products, whose state the test changes between their reads.
 */
final class RebuildAliasWritesTest extends TestCase
{
    use UsesTemporarySearchAlias;

    private const array IDS = [
        '0198a1f0-0000-7000-8000-000000000001',
        '0198a1f0-0000-7000-8000-000000000002',
        '0198a1f0-0000-7000-8000-000000000003',
        '0198a1f0-0000-7000-8000-000000000004',
    ];

    /** @var array<string, string> id => the current name of the product */
    private array $names = [];
    private FixedCatalogClock $clock;
    private CallbackProductSearchSource $source;

    protected function setUp(): void
    {
        $this->clock = new FixedCatalogClock();
        $this->source = new CallbackProductSearchSource(self::IDS, $this->snapshot(...));
        foreach (self::IDS as $id) {
            $this->names[$id] = 'Initial '.$id;
        }
        $this->maintenance()->setup();
    }

    public function testAWriteBeforeTheBatchOfItsProductIsInTheNewIndexAndItsStaleBatchItemDoesNotFailTheRebuild(): void
    {
        $http = $this->bulks([]);
        $http->onBulk = function (int $bulk): void {
            if (1 === $bulk) {
                // The batch has read the product; the change is committed and reindexed before the batch is written.
                $this->change(self::IDS[0], 'Changed before its batch');
            }
        };

        $report = $this->rebuilder($http)->rebuild(2);

        self::assertSame(ActivationResult::Activated, $report->outcome, (string) $report->failure);
        self::assertSame('Changed before its batch', $this->activeName(self::IDS[0]));
        self::assertSame('Initial '.self::IDS[1], $this->activeName(self::IDS[1]));
        self::assertSame([], $this->rebuildAliasTargets());
    }

    public function testAWriteAfterTheBatchOfItsProductIsInTheNewIndex(): void
    {
        $http = $this->bulks([]);
        $http->onBulk = function (int $bulk): void {
            if (2 === $bulk) {
                $this->change(self::IDS[0], 'Changed after its batch');
            }
        };

        $report = $this->rebuilder($http)->rebuild(2);

        self::assertSame(ActivationResult::Activated, $report->outcome, (string) $report->failure);
        self::assertSame('Changed after its batch', $this->activeName(self::IDS[0]));
    }

    public function testAWriteBeforeTheRetryOfATransientlyRejectedBatchItemIsInTheNewIndex(): void
    {
        // The first batch has its first item rejected (429); the product changes before that item is written again,
        // so the retried item is older than the single write (409) and stays as the single write left it.
        $http = $this->bulks([['transient' => [0]]]);
        $http->onBulk = function (int $bulk): void {
            if (2 === $bulk) {
                $this->change(self::IDS[0], 'Changed before the retry');
            }
        };

        $report = $this->rebuilder($http)->rebuild(2);

        self::assertSame(ActivationResult::Activated, $report->outcome, (string) $report->failure);
        self::assertSame([1, 1, 2], $http->forwardedItems);
        self::assertSame('Changed before the retry', $this->activeName(self::IDS[0]));
    }

    /**
     * Two single writes read their products before the rebuild creates its index (and its rebuild alias); the products
     * change again (a newer committed state, read by the batches) and the writes send their _bulk while the rebuild
     * fills the index: one before the batch of its product, one after it. The first reaches the new index through the
     * rebuild alias and the batch replaces it; the second is older than the batch already there (409 on the rebuild
     * alias) and leaves it. Either way the new index ends with the newer state of the batches.
     */
    public function testOlderWritesReadBeforeTheRebuildIndexExistsAndSentDuringTheFillLeaveTheNewerBatchStateInTheNewIndex(): void
    {
        $this->clock->advance('+1 second');
        $this->names[self::IDS[0]] = 'Older read, written before its batch';
        $this->names[self::IDS[1]] = 'Older read, written after its batch';
        $version = ProductIndexing::version($this->clock->now());
        $documents = array_map(fn (string $id) => new ProductDocumentBuilder()->build($this->snapshot($id), null, $version), [self::IDS[0], self::IDS[1]]);
        // The newer committed state, which the batches read with a later version.
        $this->clock->advance('+1 second');
        $this->names[self::IDS[0]] = 'Newer state of the batch 0';
        $this->names[self::IDS[1]] = 'Newer state of the batch 1';
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(2.0), $this->alias());
        $outcomes = [];
        /** @var array<int, mixed> $inTheNewIndex the name in the new index right after each write, null without one */
        $inTheNewIndex = [];
        $http = $this->bulks([]);
        $http->onBulk = function (int $bulk) use ($indexer, $documents, &$outcomes, &$inTheNewIndex): void {
            if (1 === $bulk || 2 === $bulk) {
                $outcomes[] = $indexer->index($documents[$bulk - 1]);
                $new = $this->rebuildAliasTargets();
                $inTheNewIndex[$bulk - 1] = 1 === \count($new) ? $this->nameIn($new[0], self::IDS[$bulk - 1]) : null;
            }
        };

        $report = $this->rebuilder($http)->rebuild(2);

        self::assertSame(ActivationResult::Activated, $report->outcome, (string) $report->failure);
        // The aliases decide the outcomes: the previous index holds nothing newer.
        self::assertSame([IndexOutcome::Indexed, IndexOutcome::Indexed], $outcomes);
        // The write before the batch reached the new index; the write after it found the newer batch and left it.
        self::assertSame(['Older read, written before its batch', 'Newer state of the batch 1'], $inTheNewIndex);
        self::assertSame('Newer state of the batch 0', $this->activeName(self::IDS[0]));
        self::assertSame('Newer state of the batch 1', $this->activeName(self::IDS[1]));
    }

    public function testAProductCreatedDuringTheRebuildAboveTheCursorIsInTheNewIndex(): void
    {
        $created = '0198a1f0-0000-7000-8000-000000000009';
        $http = $this->bulks([]);
        $http->onBulk = function (int $bulk) use ($created): void {
            if (1 === $bulk) {
                // The first batch read the first two products; the third batch reads the new one.
                $this->create($created, 'Created above the cursor');
            }
        };

        $report = $this->rebuilder($http)->rebuild(2);

        self::assertSame(ActivationResult::Activated, $report->outcome, (string) $report->failure);
        self::assertSame(\count(self::IDS) + 1, $report->documents);
        self::assertSame('Created above the cursor', $this->activeName($created));
        self::assertSame([], $this->rebuildAliasTargets());
    }

    /**
     * The batches never read a product created below the cursor, but its single write reaches the new index through
     * the rebuild alias: the new index holds one document more than the batches wrote. The exact count of verify fails
     * the rebuild (docs/features/walking-skeleton/spec.md, "Ograniczenia tej przebudowy"); the alias stays, the product
     * is in the active index through its write to the alias, and the new index goes with the rebuild alias.
     */
    public function testAProductCreatedDuringTheRebuildBelowTheCursorFailsTheRebuildAndStaysInTheActiveIndex(): void
    {
        $created = '0198a1f0-0000-7000-8000-000000000000';
        $previous = $this->maintenance()->activeIndex();
        $indexesBefore = $this->aliasIndexes();
        $http = $this->bulks([]);
        $http->onBulk = function (int $bulk) use ($created): void {
            if (2 === $bulk) {
                $this->create($created, 'Created below the cursor');
            }
        };

        $report = $this->rebuilder($http)->rebuild(2);

        self::assertSame(ActivationResult::NotActivated, $report->outcome);
        self::assertStringContainsString('5 documents, 4 were written', (string) $report->failure);
        self::assertSame([$previous], $this->aliasTargets());
        self::assertSame($indexesBefore, $this->aliasIndexes(), 'The new index was not deleted.');
        self::assertSame([], $this->rebuildAliasTargets());
        self::assertSame('Created below the cursor', $this->activeName($created));
    }

    public function testResetStillRequiresTheNewIndexToBeEmpty(): void
    {
        // A single write that reaches the empty index of a reset through the rebuild alias, before its verification.
        $previous = $this->maintenance()->activeIndex();
        $indexesBefore = $this->aliasIndexes();
        $written = false;
        $http = new RecordingHttpClient(self::clientFactory()->httpClient(30.0));
        $http->before = function (RequestInterface $request) use (&$written): void {
            if (!$written && str_ends_with($request->getUri()->getPath(), '/_refresh')) {
                $written = true;
                $this->change(self::IDS[0], 'Written during the reset');
            }
        };

        try {
            $this->rebuilder($http)->reset();
            self::fail('The reset switched the alias to an index that is not empty.');
        } catch (SearchIndexError $e) {
            self::assertStringContainsString('1 documents, 0 were written', $e->getMessage());
        }

        self::assertTrue($written);
        self::assertSame([$previous], $this->aliasTargets());
        self::assertSame($indexesBefore, $this->aliasIndexes());
        self::assertSame([], $this->rebuildAliasTargets());
    }

    /**
     * The read of a single write happens before the alias switch, its _bulk after the switch and the deletion of the
     * previous index: the item of the rebuild alias (gone with the switch) answers 404 and is skipped, the item of the
     * alias writes to the new index.
     */
    public function testAWriteReadBeforeTheSwitchAndWrittenAfterTheDeletionOfThePreviousIndexIsInTheNewIndex(): void
    {
        $previous = $this->maintenance()->activeIndex();
        $new = $this->maintenance()->createIndex();
        $documents = array_map(fn (string $id) => new ProductDocumentBuilder()->build($this->snapshot($id), null, ProductIndexing::version($this->clock->now())), self::IDS);
        self::assertSame('none', \$this->maintenance()->write(\$new, \$documents)->describeProblems());
        $this->maintenance()->verify($new, \count(self::IDS));
        $offers = new InMemoryProductOfferFacts();
        $offers->onRead = function () use ($new, $previous): void {
            self::assertSame(ActivationResult::Activated, $this->maintenance()->activate($new, $previous));
            $this->maintenance()->deleteIndex($previous);
        };
        $this->clock->advance('+1 second');
        $this->names[self::IDS[0]] = 'Read before the switch';

        self::assertSame(ReindexOutcome::Indexed, $this->indexing($offers)->reindex(self::IDS[0]));

        self::assertSame([$new], $this->aliasTargets());
        self::assertSame('Read before the switch', $this->activeName(self::IDS[0]));
    }

    /**
     * A writer process changes the products and reindexes each change (a single write, retried on a transient
     * failure like a Messenger message) in a loop while this process rebuilds the index several times. After every
     * rebuild the writer pauses after its current write, and every product in the active index must have the state
     * the writer committed last. The check does not depend on how the two processes interleave: the writer is paused
     * and every write it committed has completed.
     */
    public function testSingleWritesInParallelWithRebuildsLeaveEveryProductInItsLastStateAfterEachRebuild(): void
    {
        $products = 12;
        $rebuilds = 5;
        $ids = [];
        for ($i = 1; $i <= $products; ++$i) {
            $ids[] = \sprintf('0198a1f0-0000-7000-8000-%012d', 100 + $i);
        }
        $writer = new ParallelSearchWriter($ids, $this->alias());
        // Slow batches widen the time in which the writer's changes fall into the rebuild.
        $http = $this->bulks([]);
        $http->onBulk = static function (): void {
            usleep(10_000);
        };
        $rebuilder = new ProductSearchIndexRebuilder(
            new CallbackProductSearchSource($ids, $writer->snapshotOf(...)),
            $this->maintenance(longHttpClient: $http, sleeper: static function (int $milliseconds): void {
            }),
            self::freeLock(),
            new ProductDocumentBuilder(),
            new InMemoryProductOfferFacts(),
            new SystemClock(),
            new InMemoryProductRatings(),
        );

        $writer->start();
        try {
            $writesDuringRebuilds = 0;
            for ($rebuild = 1; $rebuild <= $rebuilds; ++$rebuild) {
                $before = $writer->writes();
                $report = $rebuilder->rebuild(2);
                $writesDuringRebuilds += $writer->writes() - $before;
                self::assertSame(ActivationResult::Activated, $report->outcome, \sprintf('Rebuild %d: %s', $rebuild, $report->failure));

                $writer->pause();
                foreach ($ids as $id) {
                    self::assertSame($writer->nameOf($id), $this->activeName($id), \sprintf('Rebuild %d, product %s.', $rebuild, $id));
                }
                self::assertSame([], $this->rebuildAliasTargets());
                $writer->resume();
            }
        } finally {
            $outcome = $writer->stop();
        }

        self::assertSame([], $outcome['failures'], 'The writer had failures (a message in failed).');
        self::assertGreaterThan(0, $writesDuringRebuilds, 'No write fell into a rebuild.');
    }

    public function testASingleWriteReachesTheRebuildIndexWithoutReadingItsVersionAndNeverWaitsForIt(): void
    {
        // A single write makes no request besides its bulk: it neither reads the index of the rebuild alias nor waits
        // for a rebuild. An incompatible deployment never runs beside a rebuild (setup in the Job migrate refuses it), and
        // a batch or the finalization ends a run on an index of another version, so this write only goes into an index
        // that is never activated.
        $previous = $this->maintenance()->activeIndex();
        $new = $this->maintenance()->createIndex();
        IndexMeta::setDocumentVersion(self::esClient(), $new, ProductIndexDefinition::DOCUMENT_VERSION + 1);

        $this->change(self::IDS[0], 'Written beside a rebuild of another version');

        self::assertSame('Written beside a rebuild of another version', $this->nameIn($previous, self::IDS[0]));
        self::assertSame('Written beside a rebuild of another version', $this->nameIn($new, self::IDS[0]));
    }

    public function testASingleWriteReachesTheRebuildIndexWithoutADocumentVersionToo(): void
    {
        // An index without _meta.document_version holds version 1, not the current one, as in the test above: a single write
        // does not read the version, and a batch or the finalization ends the run on this index.
        $previous = $this->maintenance()->activeIndex();
        $new = $this->maintenance()->createIndex();
        IndexMeta::setDocumentVersion(self::esClient(), $new, null);

        $this->change(self::IDS[0], 'Written during an older rebuild');

        self::assertSame('Written during an older rebuild', $this->nameIn($new, self::IDS[0]));
        self::assertSame('Written during an older rebuild', $this->nameIn($previous, self::IDS[0]));
    }

    private function change(string $id, string $name): void
    {
        $this->clock->advance('+1 second');
        $this->names[$id] = $name;
        self::assertSame(ReindexOutcome::Indexed, $this->indexing(new InMemoryProductOfferFacts())->reindex($id));
    }

    private function indexing(InMemoryProductOfferFacts $offers): ProductIndexing
    {
        return new ProductIndexing(
            $this->source(),
            $offers,
            new ElasticsearchProductIndexer(self::clientFactory()->create(2.0), $this->alias()),
            new ProductDocumentBuilder(),
            $this->clock,
            new InMemoryProductRatings(),
        );
    }

    private function rebuilder(ClientInterface $http): ProductSearchIndexRebuilder
    {
        return new ProductSearchIndexRebuilder(
            $this->source(),
            $this->maintenance(longHttpClient: $http, sleeper: static function (int $milliseconds): void {
            }),
            self::freeLock(),
            new ProductDocumentBuilder(),
            new InMemoryProductOfferFacts(),
            $this->clock,
            new InMemoryProductRatings(),
        );
    }

    private function source(): CallbackProductSearchSource
    {
        return $this->source;
    }

    /**
     * A product created (committed, then indexed by its ProductCreated) while the rebuild runs.
     */
    private function create(string $id, string $name): void
    {
        $this->clock->advance('+1 second');
        $this->names[$id] = $name;
        $this->source->add($id);
        self::assertSame(ReindexOutcome::Indexed, $this->indexing(new InMemoryProductOfferFacts())->reindex($id));
    }

    private function snapshot(string $id): ProductSearchSnapshot
    {
        return ParallelSearchWriter::snapshot($id, $this->names[$id]);
    }

    /**
     * @param list<'unavailable'|'timeout'|array{transient?: list<int>, permanent?: list<int>, gone?: array<int, string>}> $script
     */
    private function bulks(array $script): ScriptedBulkFaultsHttpClient
    {
        return new ScriptedBulkFaultsHttpClient(self::clientFactory()->httpClient(30.0), $script);
    }

    private function nameIn(string $index, string $id): mixed
    {
        $response = ElasticsearchErrorClassifier::request('read document', static fn () => self::esClient()->get(['index' => $index, 'id' => $id]), [404]);
        if (404 === $response->getStatusCode()) {
            return null;
        }
        $source = $response->asArray()['_source'] ?? null;

        return \is_array($source) ? ($source['name'] ?? null) : null;
    }

    private function activeName(string $id): mixed
    {
        // A real-time get: sees the last write whatever the refresh interval.
        $stored = self::esClient()->get(['index' => $this->alias(), 'id' => $id]);
        \assert($stored instanceof Elasticsearch);
        $source = $stored['_source'];
        \assert(\is_array($source));

        return $source['name'] ?? null;
    }

    private static function freeLock(): SearchIndexRebuildLock
    {
        return new class implements SearchIndexRebuildLock {
            public function tryAcquire(): bool
            {
                return true;
            }

            public function tryShareInTransaction(): bool
            {
                return true;
            }

            public function release(): void
            {
            }
        };
    }
}
