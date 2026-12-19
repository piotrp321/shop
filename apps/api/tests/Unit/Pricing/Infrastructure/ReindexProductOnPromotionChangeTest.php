<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Infrastructure;

use App\Catalog\Application\Search\IndexOutcome;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductFacts;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ProductSearchSnapshot;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Application\Search\VariantFacts;
use App\Catalog\Domain\Product\ProductStatus;
use App\Pricing\Domain\Promotion\PromotionPriceChangeSource;
use App\Pricing\Domain\Promotion\PromotionPricesChanged;
use App\Pricing\Infrastructure\Search\ReindexProductOnPromotionChange;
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

final class ReindexProductOnPromotionChangeTest extends TestCase
{
    private const string PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-000000000001';
    private const string OTHER_PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-000000000003';
    private const string OTHER_VARIANT = '0192f0c4-7c1a-7c4e-9a6e-000000000031';
    private const string VARIANT = '0192f0c4-7c1a-7c4e-9a6e-000000000011';
    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-0000000000c1';

    private InMemoryProductOfferFacts $offers;
    private RecordingProductIndexer $indexer;
    private SpyStorefrontCatalogCache $storefront;

    protected function setUp(): void
    {
        $this->offers = new InMemoryProductOfferFacts([self::PRODUCT => new ProductFacts(4_720, [self::VARIANT => new VariantFacts(4_720, true)])]);
        $this->indexer = new RecordingProductIndexer();
        $this->storefront = new SpyStorefrontCatalogCache();
    }

    public function testReindexesTheProductWithItsCurrentOffer(): void
    {
        $this->consumer()(new PromotionPricesChanged(self::PRODUCT, PromotionPriceChangeSource::Promotion, new \DateTimeImmutable()));

        self::assertCount(1, $this->indexer->indexed);
        self::assertSame(self::PRODUCT, $this->indexer->indexed[0]->id);
        self::assertSame(4_720, $this->indexer->indexed[0]->fromGross);
    }

    public function testAProductThatIsNotInTheDatabaseIsHandledWithoutWriting(): void
    {
        $this->consumer()(new PromotionPricesChanged('0192f0c4-7c1a-7c4e-9a6e-0000000000ff', PromotionPriceChangeSource::Promotion, new \DateTimeImmutable()));

        self::assertSame([], $this->indexer->indexed);
    }

    public function testASeedChangeIsHandledWithoutReindexing(): void
    {
        $this->consumer()(new PromotionPricesChanged(self::PRODUCT, PromotionPriceChangeSource::Seed, new \DateTimeImmutable()));

        self::assertSame([], $this->offers->asked);
        self::assertSame([], $this->indexer->indexed);
    }

    /**
     * @return iterable<string, array{\Closure(self): \Throwable}>
     */
    public static function transientFailures(): iterable
    {
        yield 'search index unavailable' => [static fn (self $test): \Throwable => $test->failIndex(new SearchUnavailable('Elasticsearch is down.'))];
        yield 'offer unavailable' => [static fn (self $test): \Throwable => $test->failOffers(new OfferFactsUnavailable('Connection lost.'))];
        yield 'any other failure' => [static fn (self $test): \Throwable => $test->failIndex(new \RuntimeException('Connection to the database lost.'))];
    }

    /**
     * @param \Closure(self): \Throwable $breakIt
     */
    #[DataProvider('transientFailures')]
    public function testATransientFailureIsRethrownForTheRetries(\Closure $breakIt): void
    {
        $failure = $breakIt($this);

        try {
            $this->consumer()(new PromotionPricesChanged(self::PRODUCT, PromotionPriceChangeSource::Promotion, new \DateTimeImmutable()));
            self::fail('The transient failure was swallowed.');
        } catch (\Throwable $e) {
            self::assertSame($failure, $e);
        }

        // The page does not come from the index: its old price is dropped while the write is retried.
        self::assertSame([[[self::PRODUCT], []]], $this->storefront->products);
    }

    public function testAPermanentFailureOfTheIndexIsNotRetried(): void
    {
        // The index refuses the document in the batch and again on its own.
        $failure = new SearchIndexError('Mapping rejected.');
        $this->indexer->willReturn($failure, $failure);

        try {
            $this->consumer()(new PromotionPricesChanged(self::PRODUCT, PromotionPriceChangeSource::Promotion, new \DateTimeImmutable()));
            self::fail('The permanent failure was swallowed.');
        } catch (UnrecoverableMessageHandlingException $e) {
            self::assertSame($failure, $e->getPrevious());
        }

        self::assertSame([[[self::PRODUCT], []]], $this->storefront->products);
    }

    /**
     * A promotion publishes one event per product: a batch writes every product once with one bulk request and
     * invalidates them once, however many of its events there are; a seed change in it is acked without work.
     */
    public function testABatchWritesAndInvalidatesEveryProductOnce(): void
    {
        $outcomes = $this->inOneBatch([
            self::promotionChange(self::PRODUCT),
            self::promotionChange(self::OTHER_PRODUCT),
            self::promotionChange(strtoupper(self::PRODUCT)),
            self::promotionChange(self::OTHER_PRODUCT, PromotionPriceChangeSource::Seed),
        ]);

        self::assertSame([null, null, null, null], $outcomes);
        self::assertSame([[self::PRODUCT, self::OTHER_PRODUCT]], $this->indexer->writes);
        self::assertSame([[[self::PRODUCT, self::OTHER_PRODUCT], []]], $this->storefront->products);
    }

    public function testAPermanentFailureOfOneProductFailsOnlyTheEventsOfThatProduct(): void
    {
        $failure = new SearchIndexError('Mapping rejected.');
        // The batch fails on the other product, then the products are written one by one: only the other one fails again.
        $this->indexer->willReturn(IndexOutcome::Indexed, new SearchIndexError('Mapping rejected.'), IndexOutcome::Indexed, $failure);

        $outcomes = $this->inOneBatch([self::promotionChange(self::PRODUCT), self::promotionChange(self::OTHER_PRODUCT), self::promotionChange(self::OTHER_PRODUCT)]);

        self::assertNull($outcomes[0]);
        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $outcomes[1]);
        self::assertSame($failure, $outcomes[1]->getPrevious());
        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $outcomes[2]);
        self::assertSame([[[self::PRODUCT, self::OTHER_PRODUCT], []]], $this->storefront->products);
    }

    public function testATransientFailureRetriesEveryEventOfTheBatchAfterThePagesAreInvalidated(): void
    {
        $failure = $this->failIndex(new SearchUnavailable('Elasticsearch is down.'));

        $outcomes = $this->inOneBatch([self::promotionChange(self::PRODUCT), self::promotionChange(self::OTHER_PRODUCT), self::promotionChange(self::PRODUCT, PromotionPriceChangeSource::Seed)]);

        self::assertSame([$failure, $failure, null], $outcomes);
        self::assertSame([[[self::PRODUCT, self::OTHER_PRODUCT], []]], $this->storefront->products);
    }

    public function testAnEventWithoutAUuidFailsAloneAndTheRestOfTheBatchIsHandled(): void
    {
        $outcomes = $this->inOneBatch([self::promotionChange('abc'), self::promotionChange(self::PRODUCT)]);

        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $outcomes[0]);
        self::assertNull($outcomes[1]);
        self::assertSame([[self::PRODUCT]], $this->indexer->writes);
        self::assertSame([[[self::PRODUCT], []]], $this->storefront->products);
    }

    private static function promotionChange(string $productId, PromotionPriceChangeSource $source = PromotionPriceChangeSource::Promotion): PromotionPricesChanged
    {
        return new PromotionPricesChanged($productId, $source, new \DateTimeImmutable());
    }

    /**
     * Hands the events to the consumer as one batch of the worker and flushes it.
     *
     * @param list<PromotionPricesChanged> $events
     *
     * @return list<\Throwable|null> the outcome of every event: null when it was acked, the failure when it was nacked
     */
    private function inOneBatch(array $events): array
    {
        $consumer = $this->consumer();
        $outcomes = [];
        foreach ($events as $i => $event) {
            $outcomes[$i] = new \LogicException('Not acknowledged.');
            $consumer($event, new Acknowledger(ReindexProductOnPromotionChange::class, static function (?\Throwable $failure) use (&$outcomes, $i): void {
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

    public function failIndex(\Throwable $failure): \Throwable
    {
        $this->indexer->willReturn($failure);

        return $failure;
    }

    public function failOffers(\Throwable $failure): \Throwable
    {
        $this->offers->failure = $failure;

        return $failure;
    }

    private function consumer(): ReindexProductOnPromotionChange
    {
        $source = new InMemoryProductSearchSource([
            new ProductSearchSnapshot(self::PRODUCT, 'Kurtka', 1, '', self::CATEGORY, [], [[self::CATEGORY]], null, ['Odzież'], [], [['id' => self::VARIANT, 'values' => []]], ProductStatus::Published, 0, 1),
            new ProductSearchSnapshot(self::OTHER_PRODUCT, 'Czapka', 2, '', self::CATEGORY, [], [[self::CATEGORY]], null, ['Odzież'], [], [['id' => self::OTHER_VARIANT, 'values' => []]], ProductStatus::Published, 0, 1),
        ]);

        return new ReindexProductOnPromotionChange(
            new ProductIndexing($source, $this->offers, $this->indexer, new ProductDocumentBuilder(), new FixedCatalogClock(), new InMemoryProductRatings()),
            $this->storefront,
        );
    }
}
