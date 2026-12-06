<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Infrastructure;

use App\Catalog\Application\Query\ProductPageKeys;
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
use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\StockChangeSource;
use App\Inventory\Domain\Stock\StockLevelChanged;
use App\Inventory\Infrastructure\Search\RefreshProductOnStockLevelChange;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use App\Tests\Support\InMemory\FixedCatalogClock;
use App\Tests\Support\InMemory\InMemoryCatalogVariants;
use App\Tests\Support\InMemory\InMemoryProductOfferFacts;
use App\Tests\Support\InMemory\RecordingProductIndexer;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use App\Tests\Support\ListingPurgesDouble;
use App\Tests\Unit\Catalog\Search\InMemoryProductSearchSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\Acknowledger;

/**
 * One handler for both effects of a change of the availability level: Catalog is asked for the variant once, the
 * product is written to the index when the change decides whether it can be bought, then its pages are invalidated
 * (the label of the level is on them); a failure of the index does not keep the pages stale.
 */
final class RefreshProductOnStockLevelChangeTest extends TestCase
{
    use ListingPurgesDouble;

    private const string VARIANT = '0192f0c4-7c1a-7c4e-9a6e-000000000011';
    private const string PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-000000000001';
    private const string SECOND_VARIANT = '0192f0c4-7c1a-7c4e-9a6e-000000000012';
    private const string OTHER_VARIANT = '0192f0c4-7c1a-7c4e-9a6e-000000000031';
    private const string OTHER_PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-000000000003';
    private const string VARIANT_OF_A_MISSING_PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-000000000022';
    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-0000000000c1';

    private InMemoryCatalogVariants $catalog;
    private InMemoryProductOfferFacts $offers;
    private RecordingProductIndexer $indexer;
    private SpyStorefrontCache $cache;

    protected function setUp(): void
    {
        $this->catalog = new InMemoryCatalogVariants([
            self::VARIANT => self::PRODUCT,
            self::SECOND_VARIANT => self::PRODUCT,
            self::OTHER_VARIANT => self::OTHER_PRODUCT,
            self::VARIANT_OF_A_MISSING_PRODUCT => '0192f0c4-7c1a-7c4e-9a6e-0000000000ff',
        ]);
        $this->offers = new InMemoryProductOfferFacts([self::PRODUCT => new ProductFacts(5_900, [self::VARIANT => new VariantFacts(5_900, true)])]);
        $this->indexer = new RecordingProductIndexer();
        $this->cache = new SpyStorefrontCache();
    }

    /**
     * @return iterable<string, array{StockChangeSource}>
     */
    public static function reindexingSources(): iterable
    {
        yield 'staff' => [StockChangeSource::Staff];
        yield 'system' => [StockChangeSource::System];
    }

    #[DataProvider('reindexingSources')]
    public function testReindexesAndInvalidatesTheProductOfTheVariantAfterOneReadOfIt(StockChangeSource $source): void
    {
        $this->consumer()(new StockLevelChanged(self::VARIANT, AvailabilityLevel::LowStock, $source, new \DateTimeImmutable(), AvailabilityLevel::OutOfStock));

        self::assertSame([[self::VARIANT]], $this->catalog->asked);
        self::assertCount(1, $this->indexer->indexed);
        self::assertSame(self::PRODUCT, $this->indexer->indexed[0]->id);
        self::assertSame(5_900, $this->indexer->indexed[0]->fromGross);
        self::assertSame(['tags:product-'.self::PRODUCT], $this->cache->calls);
    }

    public function testTheIndexIsWrittenBeforeThePagesAreInvalidated(): void
    {
        $this->cache->failure = new StorefrontCacheFailure('The store revalidation failed: HTTP 503.');

        try {
            $this->consumer()(new StockLevelChanged(self::VARIANT, AvailabilityLevel::LowStock, StockChangeSource::System, new \DateTimeImmutable(), AvailabilityLevel::OutOfStock));
            self::fail('The failed invalidation was swallowed.');
        } catch (StorefrontCacheFailure $e) {
            self::assertSame($this->cache->failure, $e);
        }
        self::assertCount(1, $this->indexer->indexed);
    }

    /**
     * @return iterable<string, array{AvailabilityLevel, AvailabilityLevel, bool}>
     */
    public static function levelChanges(): iterable
    {
        yield 'in_stock → low_stock' => [AvailabilityLevel::InStock, AvailabilityLevel::LowStock, false];
        yield 'low_stock → in_stock' => [AvailabilityLevel::LowStock, AvailabilityLevel::InStock, false];
        yield 'in_stock → out_of_stock' => [AvailabilityLevel::InStock, AvailabilityLevel::OutOfStock, true];
        yield 'low_stock → out_of_stock' => [AvailabilityLevel::LowStock, AvailabilityLevel::OutOfStock, true];
        yield 'out_of_stock → low_stock' => [AvailabilityLevel::OutOfStock, AvailabilityLevel::LowStock, true];
        yield 'out_of_stock → in_stock' => [AvailabilityLevel::OutOfStock, AvailabilityLevel::InStock, true];
    }

    /**
     * The document holds only whether a variant can be bought (available > 0), so a change between in and low stock
     * writes nothing to the index; the pages show the level, so every change invalidates them.
     */
    #[DataProvider('levelChanges')]
    public function testOnlyAChangeOfWhetherTheVariantCanBeBoughtReindexes(AvailabilityLevel $previous, AvailabilityLevel $level, bool $reindexes): void
    {
        $this->consumer()(new StockLevelChanged(self::VARIANT, $level, StockChangeSource::Staff, new \DateTimeImmutable(), $previous));

        self::assertCount($reindexes ? 1 : 0, $this->indexer->indexed);
        self::assertSame([[self::VARIANT]], $this->catalog->asked);
        self::assertSame(['tags:product-'.self::PRODUCT], $this->cache->calls);
    }

    public function testAnEventWithoutThePreviousLevelFromThePreviousVersionReindexes(): void
    {
        $event = unserialize(str_replace(
            'O:44:"App\Inventory\Domain\Stock\StockLevelChanged":5:',
            'O:44:"App\Inventory\Domain\Stock\StockLevelChanged":4:',
            preg_replace('/s:13:"previousLevel";E:\d+:"[^"]+";/', '', serialize(new StockLevelChanged(self::VARIANT, AvailabilityLevel::LowStock, StockChangeSource::Staff, new \DateTimeImmutable(), AvailabilityLevel::InStock))) ?? '',
        ));
        \assert($event instanceof StockLevelChanged);

        $this->consumer()($event);

        self::assertCount(1, $this->indexer->indexed);
    }

    public function testAVariantUnknownToCatalogIsHandledWithoutReindexingOrInvalidating(): void
    {
        $this->consumer()(new StockLevelChanged('0192f0c4-7c1a-7c4e-9a6e-0000000000ee', AvailabilityLevel::LowStock, StockChangeSource::Staff, new \DateTimeImmutable(), AvailabilityLevel::OutOfStock));

        self::assertSame([], $this->offers->asked);
        self::assertSame([], $this->indexer->indexed);
        self::assertSame([], $this->cache->calls);
    }

    public function testAProductThatIsNotInTheDatabaseIsHandledWithoutWriting(): void
    {
        $this->consumer()(new StockLevelChanged(self::VARIANT_OF_A_MISSING_PRODUCT, AvailabilityLevel::LowStock, StockChangeSource::Staff, new \DateTimeImmutable(), AvailabilityLevel::OutOfStock));

        self::assertSame([], $this->indexer->indexed);
    }

    public function testASeedChangeIsHandledWithoutAskingCatalogOrReindexing(): void
    {
        $this->consumer()(new StockLevelChanged(self::VARIANT, AvailabilityLevel::LowStock, StockChangeSource::Seed, new \DateTimeImmutable(), AvailabilityLevel::OutOfStock));

        self::assertSame([], $this->catalog->asked);
        self::assertSame([], $this->indexer->indexed);
        self::assertSame([], $this->cache->calls);
    }

    /**
     * @return iterable<string, array{\Closure(self): \Throwable}>
     */
    public static function transientFailures(): iterable
    {
        yield 'search index unavailable' => [static fn (self $test): \Throwable => $test->failIndex(new SearchUnavailable('Elasticsearch is down.'))];
        yield 'offer unavailable' => [static fn (self $test): \Throwable => $test->failOffers(new OfferFactsUnavailable('Connection lost.'))];
    }

    /**
     * @param \Closure(self): \Throwable $breakIt
     */
    #[DataProvider('transientFailures')]
    public function testATransientFailureIsRethrownForTheRetriesAfterThePagesAreInvalidated(\Closure $breakIt): void
    {
        $failure = $breakIt($this);

        try {
            $this->consumer()(new StockLevelChanged(self::VARIANT, AvailabilityLevel::LowStock, StockChangeSource::Staff, new \DateTimeImmutable(), AvailabilityLevel::OutOfStock));
            self::fail('The transient failure was swallowed.');
        } catch (\Throwable $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame(['tags:product-'.self::PRODUCT], $this->cache->calls);
    }

    public function testAPermanentFailureOfTheIndexIsNotRetriedAndThePagesAreInvalidated(): void
    {
        // The index refuses the document in the batch and again on its own.
        $failure = new SearchIndexError('Mapping rejected.');
        $this->indexer->willReturn($failure, $failure);

        try {
            $this->consumer()(new StockLevelChanged(self::VARIANT, AvailabilityLevel::LowStock, StockChangeSource::Staff, new \DateTimeImmutable(), AvailabilityLevel::OutOfStock));
            self::fail('The permanent failure was swallowed.');
        } catch (UnrecoverableMessageHandlingException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
        self::assertSame(['tags:product-'.self::PRODUCT], $this->cache->calls);
    }

    /**
     * A batch asks Catalog once for its variants, writes to the index only the products of the events that change
     * whether a variant can be bought, and invalidates every product once.
     */
    public function testABatchWritesOnlyTheProductsWhoseVariantChangedWhetherItCanBeBought(): void
    {
        $outcomes = $this->inOneBatch([
            self::levelChange(self::VARIANT, AvailabilityLevel::InStock, AvailabilityLevel::LowStock),
            self::levelChange(self::OTHER_VARIANT, AvailabilityLevel::InStock, AvailabilityLevel::OutOfStock),
            self::levelChange(self::SECOND_VARIANT, AvailabilityLevel::LowStock, AvailabilityLevel::InStock),
            self::levelChange(self::OTHER_VARIANT, AvailabilityLevel::OutOfStock, AvailabilityLevel::LowStock),
        ]);

        self::assertSame([null, null, null, null], $outcomes);
        self::assertSame([[self::VARIANT, self::OTHER_VARIANT, self::SECOND_VARIANT]], $this->catalog->asked);
        self::assertSame([[self::OTHER_PRODUCT]], $this->indexer->writes);
        self::assertSame(['tags:product-'.self::PRODUCT.' product-'.self::OTHER_PRODUCT], $this->cache->calls);
    }

    /**
     * The tags of the products and of their slugs are invalidated at once; the listings of their categories, each once,
     * wait for the next window of ListingPurges.
     */
    public function testInvalidatesTheSlugsAndQueuesTheCategoriesOfTheProductsOnce(): void
    {
        $this->catalog = new InMemoryCatalogVariants(
            [self::VARIANT => self::PRODUCT, self::OTHER_VARIANT => self::OTHER_PRODUCT],
            [
                self::PRODUCT => new ProductPageKeys(self::PRODUCT, 'kurtka', [self::CATEGORY, '0192f0c4-7c1a-7c4e-9a6e-0000000000c2']),
                self::OTHER_PRODUCT => new ProductPageKeys(self::OTHER_PRODUCT, 'czapka', [self::CATEGORY]),
            ],
        );

        $this->inOneBatch([self::levelChange(self::VARIANT, AvailabilityLevel::InStock, AvailabilityLevel::OutOfStock), self::levelChange(self::OTHER_VARIANT, AvailabilityLevel::InStock, AvailabilityLevel::OutOfStock)]);

        self::assertSame(['tags:product-'.self::PRODUCT.' product-slug-kurtka product-'.self::OTHER_PRODUCT.' product-slug-czapka'], $this->cache->calls);
        self::assertSame(['category-'.self::CATEGORY, 'category-0192f0c4-7c1a-7c4e-9a6e-0000000000c2'], $this->listed);
    }

    public function testAPermanentFailureOfOneProductFailsOnlyTheEventsOfThatProduct(): void
    {
        $failure = new SearchIndexError('Mapping rejected.');
        // The batch writes the products in the order of the source, then one by one in the order of the events.
        $this->indexer->willReturn(IndexOutcome::Indexed, new SearchIndexError('Mapping rejected.'), $failure, IndexOutcome::Indexed);

        $outcomes = $this->inOneBatch([
            self::levelChange(self::OTHER_VARIANT, AvailabilityLevel::InStock, AvailabilityLevel::OutOfStock),
            self::levelChange(self::VARIANT, AvailabilityLevel::InStock, AvailabilityLevel::OutOfStock),
            self::levelChange(self::OTHER_VARIANT, AvailabilityLevel::OutOfStock, AvailabilityLevel::InStock),
        ]);

        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $outcomes[0]);
        self::assertSame($failure, $outcomes[0]->getPrevious());
        self::assertNull($outcomes[1]);
        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $outcomes[2]);
        self::assertSame($failure, $outcomes[2]->getPrevious());
    }

    /** An event that wrote nothing to the index only needed the invalidation, which ran, so it is not failed with the product. */
    public function testAPermanentFailureOfAProductDoesNotFailItsEventsThatWroteNothing(): void
    {
        $failure = new SearchIndexError('Mapping rejected.');
        $this->indexer->willReturn($failure, $failure);

        $outcomes = $this->inOneBatch([
            self::levelChange(self::VARIANT, AvailabilityLevel::InStock, AvailabilityLevel::OutOfStock),
            self::levelChange(self::SECOND_VARIANT, AvailabilityLevel::InStock, AvailabilityLevel::LowStock),
        ]);

        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $outcomes[0]);
        self::assertNull($outcomes[1]);
        self::assertSame(['tags:product-'.self::PRODUCT], $this->cache->calls);
    }

    private static function levelChange(string $variantId, AvailabilityLevel $previous, AvailabilityLevel $level): StockLevelChanged
    {
        return new StockLevelChanged($variantId, $level, StockChangeSource::Staff, new \DateTimeImmutable(), $previous);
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

    /**
     * Hands the events to the consumer as one batch of the worker and flushes it.
     *
     * @param list<StockLevelChanged> $events
     *
     * @return list<\Throwable|null> the outcome of every event: null when it was acked, the failure when it was nacked
     */
    private function inOneBatch(array $events): array
    {
        $consumer = $this->consumer();
        $outcomes = [];
        foreach ($events as $i => $event) {
            $outcomes[$i] = new \LogicException('Not acknowledged.');
            $consumer($event, new Acknowledger(RefreshProductOnStockLevelChange::class, static function (?\Throwable $failure) use (&$outcomes, $i): void {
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

    private function consumer(): RefreshProductOnStockLevelChange
    {
        $source = new InMemoryProductSearchSource([
            new ProductSearchSnapshot(self::PRODUCT, 'Kurtka', 'kurtka', '', self::CATEGORY, [], [[self::CATEGORY]], null, ['Odzież'], [], [['id' => self::VARIANT, 'values' => []], ['id' => self::SECOND_VARIANT, 'values' => []]], ProductStatus::Published, 0, 1),
            new ProductSearchSnapshot(self::OTHER_PRODUCT, 'Czapka', 'czapka', '', self::CATEGORY, [], [[self::CATEGORY]], null, ['Odzież'], [], [['id' => self::OTHER_VARIANT, 'values' => []]], ProductStatus::Published, 0, 1),
        ]);

        return new RefreshProductOnStockLevelChange(
            $this->catalog->queryBus(),
            new ProductIndexing($source, $this->offers, $this->indexer, new ProductDocumentBuilder(), new FixedCatalogClock()),
            $this->cache,
            $this->listingPurges(),
        );
    }
}
