<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Command\CategoryReindexCompletion;
use App\Catalog\Application\Command\CategoryReindexRun;
use App\Catalog\Application\Command\ReindexCategoryBatch;
use App\Catalog\Application\Command\ReindexCategoryBatchHandler;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ProductSearchSnapshot;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Product\ProductStatus;
use App\Tests\Support\InMemory\FixedCatalogClock;
use App\Tests\Support\InMemory\InMemoryProductOfferFacts;
use App\Tests\Support\InMemory\InMemoryProductRatings;
use App\Tests\Support\InMemory\RecordingProductIndexer;
use App\Tests\Support\InMemory\SpyStorefrontCatalogCache;
use App\Tests\Unit\Catalog\Search\InMemoryProductSearchSource;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * One step of the chain that reindexes a category subtree: the run is locked first, a step other than the next one or
 * of a finished run changes nothing, a step sends the next products of the subtree after the cursor to the workers of
 * the index in batches, moves the run on and sends the next step, and the last step sets the total of the batches and,
 * when the workers counted them all, completes the run. The products with a parameter are written by the step itself.
 */
final class ReindexCategoryBatchHandlerTest extends TestCase
{
    private const string RUN = '00000000-0000-4000-8000-000000000001';
    private const string CATEGORY = 'c0000000-0000-4000-8000-000000000001';
    private const string OTHER_CATEGORY = 'c0000000-0000-4000-8000-000000000002';
    private const array SUBTREE = [
        'a0000000-0000-4000-8000-000000000001',
        'a0000000-0000-4000-8000-000000000002',
        'a0000000-0000-4000-8000-000000000003',
        'a0000000-0000-4000-8000-000000000004',
        'a0000000-0000-4000-8000-000000000005',
    ];
    private const string OUTSIDE = 'b0000000-0000-4000-8000-000000000001';

    private InMemoryCategoryReindexRuns $runs;
    private InMemorySubtreeProductIds $subtrees;
    private InMemoryParameterProductIds $withParameter;
    private RecordingProductIndexer $indexer;
    private InMemoryProductOfferFacts $offers;
    private InMemoryProductSearchSource $source;
    private RecordingCategoryReindexBatches $batches;
    private RecordingProductRefreshBatches $refreshBatches;
    private SpyStorefrontCatalogCache $cache;
    private FixedCatalogClock $clock;

    protected function setUp(): void
    {
        $this->runs = new InMemoryCategoryReindexRuns();
        $this->runs->runs[self::RUN] = new CategoryReindexRun(self::RUN, self::CATEGORY, null, 0, false);
        $this->subtrees = new InMemorySubtreeProductIds([self::CATEGORY => self::SUBTREE, self::OTHER_CATEGORY => [self::OUTSIDE]]);
        $this->withParameter = new InMemoryParameterProductIds();
        $this->indexer = new RecordingProductIndexer();
        $this->offers = new InMemoryProductOfferFacts();
        $this->source = new InMemoryProductSearchSource(array_map(self::snapshot(...), [...self::SUBTREE, self::OUTSIDE]));
        $this->batches = new RecordingCategoryReindexBatches();
        $this->refreshBatches = new RecordingProductRefreshBatches();
        $this->cache = new SpyStorefrontCatalogCache();
        $this->clock = new FixedCatalogClock();
    }

    public function testAStepSendsTheNextProductsOfTheSubtreeInBatchesAndMovesTheRunOn(): void
    {
        $this->handle(0);

        self::assertSame([[self::RUN, 0, [self::SUBTREE[0], self::SUBTREE[1]]], [self::RUN, 1, [self::SUBTREE[2]]]], $this->refreshBatches->sent);
        self::assertSame([], $this->indexedIds(), 'the workers of the index write them, not the step');
        self::assertEquals(new CategoryReindexRun(self::RUN, self::CATEGORY, self::SUBTREE[2], 1, false), $this->runs->runs[self::RUN]);
        self::assertSame([[self::RUN, 1]], $this->batches->sent);
        self::assertSame(0, $this->cache->invalidations);
        self::assertSame('lock', $this->runs->calls[0], 'the run is locked before anything else');
    }

    public function testTheLastStepSetsTheTotalOfTheBatchesAndLeavesTheRunToTheWorkersWhileBatchesAreMissing(): void
    {
        $this->handle(0);

        $this->handle(1);

        // The numbers of the batches go on from the first step (two batches per step).
        self::assertSame([[self::RUN, 2, [self::SUBTREE[3], self::SUBTREE[4]]]], \array_slice($this->refreshBatches->sent, 2));
        self::assertSame(3, $this->runs->runs[self::RUN]->totalBatches);
        self::assertFalse($this->runs->runs[self::RUN]->finished, 'the workers have not counted the batches');
        self::assertSame([[self::RUN, 1]], $this->batches->sent, 'no further step');
        self::assertSame(0, $this->cache->invalidations);
    }

    public function testTheLastStepCompletesTheRunWhenTheWorkersCountedEveryBatchAlready(): void
    {
        $this->subtrees = new InMemorySubtreeProductIds([self::CATEGORY => \array_slice(self::SUBTREE, 0, 3)]);
        $this->runs->runs[self::RUN] = new CategoryReindexRun(self::RUN, self::CATEGORY, self::SUBTREE[2], 1, false, null, false, null, 2);

        $this->handle(1);

        self::assertSame([], $this->refreshBatches->sent);
        self::assertSame(2, $this->runs->runs[self::RUN]->totalBatches);
        self::assertTrue($this->runs->runs[self::RUN]->finished);
        self::assertEquals($this->clock->now(), $this->runs->finishedAt[self::RUN]);
        self::assertSame(1, $this->cache->invalidations, 'the catalog is invalidated again once the documents are written');
        self::assertSame([], $this->batches->sent);
    }

    public function testASubtreeWithoutProductsCompletesInItsFirstStep(): void
    {
        $this->subtrees = new InMemorySubtreeProductIds([]);

        $this->handle(0);

        self::assertSame(0, $this->runs->runs[self::RUN]->totalBatches);
        self::assertTrue($this->runs->runs[self::RUN]->finished);
        self::assertSame(1, $this->cache->invalidations);
    }

    public function testAnotherCopyOfAStepAlreadyDoneChangesNothing(): void
    {
        $this->handle(0);
        $before = $this->runs->runs[self::RUN];

        $this->handle(0);

        self::assertCount(2, $this->refreshBatches->sent);
        self::assertSame($before, $this->runs->runs[self::RUN]);
        self::assertSame([[self::RUN, 1]], $this->batches->sent);
    }

    public function testAnotherCopyOfTheLastStepChangesNothingEvenWhenTheSubtreeChangedMeanwhile(): void
    {
        $this->handle(0);
        $this->handle(1);
        $sent = $this->refreshBatches->sent;
        $run = $this->runs->runs[self::RUN];

        $this->subtrees = new InMemorySubtreeProductIds([self::CATEGORY => \array_slice(self::SUBTREE, 0, 3)]);
        $this->handle(1);

        self::assertSame($sent, $this->refreshBatches->sent, 'no batch is sent twice');
        self::assertSame(3, $this->runs->runs[self::RUN]->totalBatches, 'the total set by the last step stays');
        self::assertEquals($run, $this->runs->runs[self::RUN]);
        self::assertSame(0, $this->cache->invalidations);
    }

    public function testAStepAheadOfTheNextOneChangesNothing(): void
    {
        $this->handle(1);

        self::assertSame([], $this->refreshBatches->sent);
        self::assertEquals(new CategoryReindexRun(self::RUN, self::CATEGORY, null, 0, false), $this->runs->runs[self::RUN]);
        self::assertSame([], $this->batches->sent);
    }

    public function testADeliveryAfterTheRunFinishedChangesNothing(): void
    {
        $this->runs->runs[self::RUN] = new CategoryReindexRun(self::RUN, self::CATEGORY, self::SUBTREE[4], 3, true);

        $this->handle(3);

        self::assertSame([], $this->refreshBatches->sent);
        self::assertSame([], $this->batches->sent);
        self::assertSame(0, $this->cache->invalidations);
        self::assertSame([], $this->runs->finishedAt, 'the finish is not written again');
    }

    public function testAStepOfARunThatDoesNotExistChangesNothing(): void
    {
        $this->handler()(new ReindexCategoryBatch('00000000-0000-4000-8000-000000000999', 0));

        self::assertSame([], $this->refreshBatches->sent);
        self::assertSame([], $this->batches->sent);
        self::assertSame(['lock'], $this->runs->calls);
    }

    public function testAFailureOfTheSearchIsLeftToTheRetriesBeforeTheRunMovesOn(): void
    {
        $this->subtrees->failure = new SearchUnavailable('Elasticsearch is down.');

        try {
            $this->handle(0);
            self::fail('The failure of the search was swallowed.');
        } catch (SearchUnavailable) {
        }

        self::assertSame([], $this->refreshBatches->sent);
        self::assertNotContains('advance', $this->runs->calls);
        self::assertSame([], $this->batches->sent);
    }

    public function testAPermanentFailureOfTheSubtreeQueryGoesToFailedWithoutRetries(): void
    {
        $failure = new SearchIndexError('The index does not exist.');
        $this->subtrees->failure = $failure;

        try {
            $this->handle(0);
            self::fail('The permanent failure was swallowed.');
        } catch (UnrecoverableMessageHandlingException $e) {
            self::assertSame($failure, $e->getPrevious());
        }

        self::assertSame([], $this->refreshBatches->sent);
        self::assertEquals(new CategoryReindexRun(self::RUN, self::CATEGORY, null, 0, false), $this->runs->runs[self::RUN]);
        self::assertSame([], $this->batches->sent);
        self::assertSame(0, $this->cache->invalidations);
    }

    public function testAFailedInvalidationAtTheEndIsThrownSoTheFinishIsRolledBackAndRetried(): void
    {
        $this->subtrees = new InMemorySubtreeProductIds([self::CATEGORY => \array_slice(self::SUBTREE, 0, 3)]);
        $this->runs->runs[self::RUN] = new CategoryReindexRun(self::RUN, self::CATEGORY, self::SUBTREE[2], 1, false, null, false, null, 2);
        $this->cache->failure = new \RuntimeException('Varnish is down.');

        $this->expectExceptionObject($this->cache->failure);

        $this->handle(1);
    }

    public function testAParameterRunIsOneReadOfTheProductsAndTheirOffersAndOneWriteToTheIndex(): void
    {
        $this->startParameterRun();
        $this->withParameter->keysById = [self::SUBTREE[0] => ['kolor'], self::SUBTREE[1] => ['kolor']];

        $this->handle(0);

        $batch = [self::SUBTREE[0], self::SUBTREE[1]];
        self::assertSame([$batch], $this->source->findManyCalls);
        self::assertSame([$batch], $this->offers->asked);
        self::assertSame([$batch], $this->indexer->writes);
        self::assertSame($this->indexer->indexed[0]->version, $this->indexer->indexed[1]->version, 'one version, taken before the reads');
        self::assertSame([], $this->refreshBatches->sent, 'a parameter run writes in its step');
    }

    public function testAParameterRunPassesOverAProductTheDatabaseNoLongerHas(): void
    {
        $this->startParameterRun();
        $this->withParameter->keysById = [self::SUBTREE[0] => ['kolor'], self::SUBTREE[1] => ['kolor']];
        $this->source = new InMemoryProductSearchSource([self::snapshot(self::SUBTREE[1])]);

        $this->handle(0);

        self::assertSame([self::SUBTREE[1]], $this->indexedIds());
        self::assertEquals(new CategoryReindexRun(self::RUN, null, self::SUBTREE[1], 1, false, 'kolor'), $this->runs->runs[self::RUN]);
        self::assertSame([[self::RUN, 1]], $this->batches->sent);
    }

    public function testAParameterRunLeavesATransientFailureOfTheIndexOrOfTheOffersToTheRetriesBeforeItMovesOn(): void
    {
        $this->startParameterRun();
        $this->withParameter->keysById = [self::SUBTREE[0] => ['kolor']];

        $this->indexer->willReturn(new SearchUnavailable('Elasticsearch is down.'));
        try {
            $this->handle(0);
            self::fail('The failure of the index was swallowed.');
        } catch (SearchUnavailable) {
        }

        $this->indexer->willReturn();
        $this->offers->failure = new OfferFactsUnavailable('Reading the product offers failed.');
        try {
            $this->handle(0);
            self::fail('The failure of the offers was swallowed.');
        } catch (OfferFactsUnavailable) {
        }

        self::assertNotContains('advance', $this->runs->calls);
        self::assertSame([], $this->batches->sent);
    }

    public function testAParameterRunSendsAPermanentFailureOfTheIndexToFailedWithoutRetries(): void
    {
        $this->startParameterRun();
        $this->withParameter->keysById = [self::SUBTREE[0] => ['kolor']];
        $failure = new SearchIndexError('Mapping rejected.');
        $this->indexer->willReturn($failure);

        try {
            $this->handle(0);
            self::fail('The permanent failure was swallowed.');
        } catch (UnrecoverableMessageHandlingException $e) {
            self::assertSame($failure, $e->getPrevious());
        }

        self::assertSame([], $this->batches->sent);
    }

    public function testAParameterRunReindexesOnlyTheScannedProductsWithTheParameterAndMovesTheCursorToTheLastScanned(): void
    {
        $this->startParameterRun();
        $this->withParameter->keysById = [
            self::SUBTREE[0] => ['kolor'],
            self::SUBTREE[1] => ['material'],
            self::SUBTREE[2] => ['kolor'],
            self::SUBTREE[3] => ['kolor'],
        ];

        $this->handle(0);

        self::assertSame([self::SUBTREE[0], self::SUBTREE[2]], $this->indexedIds());
        self::assertEquals(new CategoryReindexRun(self::RUN, null, self::SUBTREE[2], 1, false, 'kolor'), $this->runs->runs[self::RUN]);
        self::assertSame([[self::RUN, 1]], $this->batches->sent);
    }

    public function testAParameterRunWritesAtMostTheBatchSizeAndTheCursorStopsBeforeTheNextMatch(): void
    {
        $this->startParameterRun();
        $this->withParameter->keysById = [
            self::SUBTREE[0] => ['kolor'],
            self::SUBTREE[1] => ['kolor'],
            self::SUBTREE[2] => ['kolor'],
            self::SUBTREE[3] => ['kolor'],
        ];

        $this->handle(0);

        // A scan of three with a batch of two: the third match waits for the next batch.
        self::assertSame([self::SUBTREE[0], self::SUBTREE[1]], $this->indexedIds());
        self::assertEquals(new CategoryReindexRun(self::RUN, null, self::SUBTREE[1], 1, false, 'kolor'), $this->runs->runs[self::RUN]);
    }

    public function testAParameterRunScanWithoutMatchesStillAdvancesAndTheNullCursorFinishesIt(): void
    {
        $this->startParameterRun();
        $this->withParameter->keysById = [
            self::SUBTREE[0] => ['material'],
            self::SUBTREE[1] => ['material'],
            self::SUBTREE[2] => ['material'],
            self::SUBTREE[3] => ['kolor'],
        ];

        $this->handle(0);

        self::assertSame([], $this->indexer->indexed);
        self::assertEquals(new CategoryReindexRun(self::RUN, null, self::SUBTREE[2], 1, false, 'kolor'), $this->runs->runs[self::RUN]);
        self::assertSame([[self::RUN, 1]], $this->batches->sent);
        self::assertSame(0, $this->cache->invalidations);

        $this->handle(1);
        self::assertSame([self::SUBTREE[3]], $this->indexedIds());
        $this->handle(2);

        self::assertTrue($this->runs->runs[self::RUN]->finished);
        self::assertSame([[self::RUN, 1], [self::RUN, 2]], $this->batches->sent);
        self::assertSame(1, $this->cache->invalidations);
    }

    public function testAPriceRefreshStepSendsTheProductsToTheIndexLikeAnyOtherSubtreeRun(): void
    {
        $this->startPriceRefreshRun();

        $this->handle(0);

        self::assertSame([[self::RUN, 0, [self::SUBTREE[0], self::SUBTREE[1]]], [self::RUN, 1, [self::SUBTREE[2]]]], $this->refreshBatches->sent);
        self::assertEquals(new CategoryReindexRun(self::RUN, self::CATEGORY, self::SUBTREE[2], 1, false, null, true), $this->runs->runs[self::RUN]);
        self::assertSame([[self::RUN, 1]], $this->batches->sent);
    }

    public function testAPriceRefreshFinishesWithoutInvalidatingTheCatalog(): void
    {
        $this->runs->runs[self::RUN] = new CategoryReindexRun(self::RUN, self::CATEGORY, self::SUBTREE[2], 1, false, null, true, null, 2);
        $this->subtrees = new InMemorySubtreeProductIds([self::CATEGORY => \array_slice(self::SUBTREE, 0, 3)]);

        $this->handle(1);

        self::assertTrue($this->runs->runs[self::RUN]->finished);
        self::assertSame(0, $this->cache->invalidations, 'only the prices of these products changed, their batches invalidated their pages');
    }

    public function testAPriceRefreshOfACategoryWithoutProductsFinishesInItsFirstStep(): void
    {
        $this->runs->runs[self::RUN] = new CategoryReindexRun(self::RUN, 'c0000000-0000-4000-8000-000000000009', null, 0, false, null, true);

        $this->handle(0);

        self::assertSame([], $this->refreshBatches->sent);
        self::assertTrue($this->runs->runs[self::RUN]->finished);
        self::assertSame(0, $this->cache->invalidations);
    }

    public function testAPriceRefreshStepOfAnotherBatchNumberChangesNothing(): void
    {
        $this->startPriceRefreshRun();

        $this->handle(1);

        self::assertSame([], $this->refreshBatches->sent);
        self::assertFalse($this->runs->runs[self::RUN]->finished);
    }

    private function startPriceRefreshRun(): void
    {
        $this->runs->runs[self::RUN] = new CategoryReindexRun(self::RUN, self::CATEGORY, null, 0, false, null, true);
    }

    private function startParameterRun(): void
    {
        $this->runs->runs[self::RUN] = new CategoryReindexRun(self::RUN, null, null, 0, false, 'kolor');
    }

    private function handle(int $batch): void
    {
        $this->handler()(new ReindexCategoryBatch(self::RUN, $batch));
    }

    private function handler(): ReindexCategoryBatchHandler
    {
        return new ReindexCategoryBatchHandler(
            $this->runs,
            $this->subtrees,
            $this->withParameter,
            new ProductIndexing($this->source, $this->offers, $this->indexer, new ProductDocumentBuilder(), $this->clock, new InMemoryProductRatings()),
            $this->batches,
            $this->refreshBatches,
            new CategoryReindexCompletion($this->runs, $this->cache, $this->clock),
            2,
            3,
        );
    }

    /**
     * @return list<string>
     */
    private function indexedIds(): array
    {
        return array_map(static fn (ProductDocument $document): string => $document->id, $this->indexer->indexed);
    }

    private static function snapshot(string $id): ProductSearchSnapshot
    {
        return new ProductSearchSnapshot($id, 'Buty biegowe', crc32($id), 'Lekkie', self::CATEGORY, [], [[self::CATEGORY]], null, ['Buty'], [], [], ProductStatus::Published, 0, 1);
    }
}
