<?php

declare(strict_types=1);

namespace App\Tests\Unit\Review;

use App\Catalog\Application\Search\IndexOutcome;
use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ProductSearchSnapshot;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Product\ProductStatus;
use App\Review\Domain\ProductRatingChanged;
use App\Review\Infrastructure\Search\RefreshProductOnRatingChange;
use App\Tests\Support\InMemory\FixedCatalogClock;
use App\Tests\Support\InMemory\InMemoryProductOfferFacts;
use App\Tests\Support\InMemory\InMemoryProductRatings;
use App\Tests\Support\InMemory\RecordingProductIndexer;
use App\Tests\Support\InMemory\SpyStorefrontCatalogCache;
use App\Tests\Unit\Catalog\Search\InMemoryProductSearchSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\Acknowledger;

/**
 * Changed ratings come in batches: every product is written to the index once and its pages are dropped once; a
 * failure of one product fails only its events, and the pages are dropped also when the write fails.
 */
final class RefreshProductOnRatingChangeTest extends TestCase
{
    private const string PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-000000000001';
    private const string OTHER_PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-000000000003';
    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-0000000000c1';

    private RecordingProductIndexer $indexer;
    private SpyStorefrontCatalogCache $storefront;

    protected function setUp(): void
    {
        $this->indexer = new RecordingProductIndexer();
        $this->storefront = new SpyStorefrontCatalogCache();
    }

    public function testAnEventHandledAtOnceWritesAndInvalidatesItsProduct(): void
    {
        $this->consumer()(self::ratingChange(self::PRODUCT));

        self::assertSame([[self::PRODUCT]], $this->indexer->writes);
        self::assertSame([[[self::PRODUCT], []]], $this->storefront->products);
    }

    public function testABatchWritesAndInvalidatesEveryProductOnce(): void
    {
        $outcomes = $this->inOneBatch([self::ratingChange(self::PRODUCT), self::ratingChange(self::OTHER_PRODUCT), self::ratingChange(strtoupper(self::PRODUCT))]);

        self::assertSame([null, null, null], $outcomes);
        self::assertSame([[self::PRODUCT, self::OTHER_PRODUCT]], $this->indexer->writes);
        self::assertSame([[[self::PRODUCT, self::OTHER_PRODUCT], []]], $this->storefront->products);
    }

    public function testAPermanentFailureOfOneProductFailsOnlyTheEventsOfThatProduct(): void
    {
        $failure = new SearchIndexError('Mapping rejected.');
        // The batch fails on the other product, then the products are written one by one: only the other one fails again.
        $this->indexer->willReturn(IndexOutcome::Indexed, new SearchIndexError('Mapping rejected.'), IndexOutcome::Indexed, $failure);

        $outcomes = $this->inOneBatch([self::ratingChange(self::PRODUCT), self::ratingChange(self::OTHER_PRODUCT)]);

        self::assertNull($outcomes[0]);
        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $outcomes[1]);
        self::assertSame($failure, $outcomes[1]->getPrevious());
        self::assertSame([[[self::PRODUCT, self::OTHER_PRODUCT], []]], $this->storefront->products);
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function batchFailures(): iterable
    {
        yield 'search index unavailable' => [new SearchUnavailable('Elasticsearch is down.')];
        yield 'any other failure' => [new \RuntimeException('Connection to the database lost.')];
    }

    #[DataProvider('batchFailures')]
    public function testAFailureOfTheBatchRetriesEveryEventAfterThePagesAreInvalidated(\Throwable $failure): void
    {
        $this->indexer->willReturn($failure);

        $outcomes = $this->inOneBatch([self::ratingChange(self::PRODUCT), self::ratingChange(self::OTHER_PRODUCT)]);

        self::assertSame([$failure, $failure], $outcomes);
        self::assertSame([[[self::PRODUCT, self::OTHER_PRODUCT], []]], $this->storefront->products);
    }

    public function testAnEventWithoutAUuidFailsAloneAndTheRestOfTheBatchIsHandled(): void
    {
        $outcomes = $this->inOneBatch([self::ratingChange('abc'), self::ratingChange(self::PRODUCT)]);

        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $outcomes[0]);
        self::assertNull($outcomes[1]);
        self::assertSame([[self::PRODUCT]], $this->indexer->writes);
    }

    private static function ratingChange(string $productId): ProductRatingChanged
    {
        return new ProductRatingChanged($productId, new \DateTimeImmutable());
    }

    /**
     * Hands the events to the consumer as one batch of the worker and flushes it.
     *
     * @param list<ProductRatingChanged> $events
     *
     * @return list<\Throwable|null> the outcome of every event: null when it was acked, the failure when it was nacked
     */
    private function inOneBatch(array $events): array
    {
        $consumer = $this->consumer();
        $outcomes = [];
        foreach ($events as $i => $event) {
            $outcomes[$i] = new \LogicException('Not acknowledged.');
            $consumer($event, new Acknowledger(RefreshProductOnRatingChange::class, static function (?\Throwable $failure) use (&$outcomes, $i): void {
                $outcomes[$i] = $failure;
            }));
        }
        try {
            $consumer->flush(true);
        } catch (\Throwable) {
            // The batch nacked its events with the failure; the worker gets them from the acknowledgers.
        }

        return array_values($outcomes);
    }

    private function consumer(): RefreshProductOnRatingChange
    {
        $source = new InMemoryProductSearchSource([
            new ProductSearchSnapshot(self::PRODUCT, 'Kurtka', 1, '', self::CATEGORY, [], [[self::CATEGORY]], null, ['Odzież'], [], [], ProductStatus::Published, 0, 1),
            new ProductSearchSnapshot(self::OTHER_PRODUCT, 'Czapka', 2, '', self::CATEGORY, [], [[self::CATEGORY]], null, ['Odzież'], [], [], ProductStatus::Published, 0, 1),
        ]);

        return new RefreshProductOnRatingChange(
            new ProductIndexing($source, new InMemoryProductOfferFacts([]), $this->indexer, new ProductDocumentBuilder(), new FixedCatalogClock(), new InMemoryProductRatings()),
            $this->storefront,
        );
    }
}
