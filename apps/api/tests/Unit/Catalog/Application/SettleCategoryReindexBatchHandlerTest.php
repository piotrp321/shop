<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Command\CategoryReindexCompletion;
use App\Catalog\Application\Command\CategoryReindexRun;
use App\Catalog\Application\Command\SettleCategoryReindexBatch;
use App\Catalog\Application\Command\SettleCategoryReindexBatchHandler;
use App\Tests\Support\InMemory\FixedCatalogClock;
use App\Tests\Support\InMemory\SpyStorefrontCatalogCache;
use PHPUnit\Framework\TestCase;

/**
 * The count of the batches of a subtree run that the workers of the index wrote: each batch once, and the run is
 * completed (finished, the catalog invalidated again) by the last batch when the producer already set the total, by
 * the last step of the producer otherwise (ReindexCategoryBatchHandlerTest).
 */
final class SettleCategoryReindexBatchHandlerTest extends TestCase
{
    private const string RUN = '00000000-0000-4000-8000-000000000001';
    private const string CATEGORY = 'c0000000-0000-4000-8000-000000000001';

    private InMemoryCategoryReindexRuns $runs;
    private SpyStorefrontCatalogCache $cache;
    private FixedCatalogClock $clock;

    protected function setUp(): void
    {
        $this->runs = new InMemoryCategoryReindexRuns();
        $this->cache = new SpyStorefrontCatalogCache();
        $this->clock = new FixedCatalogClock();
    }

    public function testABatchIsCountedAndTheRunStaysOpenWhileTheProducerHasNotSetTheTotal(): void
    {
        $this->startRun(total: null);

        $this->settle(0);
        $this->settle(1);

        self::assertSame(2, $this->runs->runs[self::RUN]->doneBatches);
        self::assertFalse($this->runs->runs[self::RUN]->finished, 'the producer may still send batches');
        self::assertSame(0, $this->cache->invalidations);
        self::assertSame('lock', $this->runs->calls[0], 'the run is locked before anything else');
    }

    public function testTheLastBatchCompletesTheRunOnce(): void
    {
        $this->startRun(total: 3);

        foreach ([2, 0, 1] as $batch) {
            $this->settle($batch);
        }

        self::assertTrue($this->runs->runs[self::RUN]->finished);
        self::assertEquals($this->clock->now(), $this->runs->finishedAt[self::RUN]);
        self::assertSame(1, $this->cache->invalidations);
    }

    public function testARepeatedBatchCountsNothingAndNeverCompletesTheRunEarly(): void
    {
        $this->startRun(total: 2);

        $this->settle(0);
        $this->settle(0);

        self::assertSame(1, $this->runs->runs[self::RUN]->doneBatches);
        self::assertFalse($this->runs->runs[self::RUN]->finished);
        self::assertSame(0, $this->cache->invalidations);
    }

    public function testABatchBeyondTheTotalIsIgnored(): void
    {
        $this->startRun(total: 1);

        $this->settle(1);

        self::assertSame(0, $this->runs->runs[self::RUN]->doneBatches);
        self::assertSame([], $this->runs->settled);
    }

    public function testTheCompletionOfAPriceRefreshDoesNotInvalidateTheCatalog(): void
    {
        $this->startRun(total: 1, priceRefresh: true);

        $this->settle(0);

        self::assertTrue($this->runs->runs[self::RUN]->finished);
        self::assertSame(0, $this->cache->invalidations);
    }

    public function testABatchOfAFinishedOrUnknownRunChangesNothing(): void
    {
        $this->runs->runs[self::RUN] = new CategoryReindexRun(self::RUN, self::CATEGORY, null, 1, true, null, false, 1, 1);

        $this->settle(0);
        $this->handler()(new SettleCategoryReindexBatch('00000000-0000-4000-8000-000000000999', 0));

        self::assertSame([], $this->runs->settled);
        self::assertSame([], $this->runs->finishedAt);
        self::assertSame(0, $this->cache->invalidations);
    }

    public function testAFailedInvalidationIsThrownSoTheCountIsRolledBackAndTheBatchRetried(): void
    {
        $this->startRun(total: 1);
        $this->cache->failure = new \RuntimeException('Varnish is down.');

        $this->expectExceptionObject($this->cache->failure);

        $this->settle(0);
    }

    private function startRun(?int $total, bool $priceRefresh = false): void
    {
        $this->runs->runs[self::RUN] = new CategoryReindexRun(self::RUN, self::CATEGORY, null, 1, false, null, $priceRefresh, $total, 0);
    }

    private function settle(int $batch): void
    {
        $this->handler()(new SettleCategoryReindexBatch(self::RUN, $batch));
    }

    private function handler(): SettleCategoryReindexBatchHandler
    {
        return new SettleCategoryReindexBatchHandler($this->runs, new CategoryReindexCompletion($this->runs, $this->cache, $this->clock));
    }
}
