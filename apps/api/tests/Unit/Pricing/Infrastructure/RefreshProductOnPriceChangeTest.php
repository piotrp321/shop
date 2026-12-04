<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Infrastructure;

use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductFacts;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ProductSearchSnapshot;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Application\Search\VariantFacts;
use App\Catalog\Domain\Product\ProductStatus;
use App\Pricing\Domain\Price\PriceChangeSource;
use App\Pricing\Domain\Price\VariantPriceChanged;
use App\Pricing\Infrastructure\Search\RefreshProductOnPriceChange;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use App\Tests\Support\InMemory\FixedCatalogClock;
use App\Tests\Support\InMemory\InMemoryCatalogVariants;
use App\Tests\Support\InMemory\InMemoryProductOfferFacts;
use App\Tests\Support\InMemory\RecordingProductIndexer;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use App\Tests\Unit\Catalog\Search\InMemoryProductSearchSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * One handler for both effects of a price change: Catalog is asked for the variant once, the product is written to the
 * index, then its pages are invalidated; a failure of the index does not keep the pages stale.
 */
final class RefreshProductOnPriceChangeTest extends TestCase
{
    private const string VARIANT = '0192f0c4-7c1a-7c4e-9a6e-000000000011';
    private const string PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-000000000001';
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
            self::VARIANT_OF_A_MISSING_PRODUCT => '0192f0c4-7c1a-7c4e-9a6e-0000000000ff',
        ]);
        $this->offers = new InMemoryProductOfferFacts([self::PRODUCT => new ProductFacts(5_900, [self::VARIANT => new VariantFacts(5_900, true)])]);
        $this->indexer = new RecordingProductIndexer();
        $this->cache = new SpyStorefrontCache();
    }

    public function testReindexesAndInvalidatesTheProductOfTheVariantAfterOneReadOfIt(): void
    {
        $this->consumer()(new VariantPriceChanged(self::VARIANT, PriceChangeSource::Staff, new \DateTimeImmutable()));

        self::assertSame([self::VARIANT], $this->catalog->asked);
        self::assertCount(1, $this->indexer->indexed);
        self::assertSame(self::PRODUCT, $this->indexer->indexed[0]->id);
        self::assertSame(5_900, $this->indexer->indexed[0]->fromGross);
        self::assertSame(['product:'.self::PRODUCT], $this->cache->calls);
    }

    public function testTheIndexIsWrittenBeforeThePagesAreInvalidated(): void
    {
        $this->cache->failure = new StorefrontCacheFailure('The store revalidation failed: HTTP 503.');

        try {
            $this->consumer()(new VariantPriceChanged(self::VARIANT, PriceChangeSource::Staff, new \DateTimeImmutable()));
            self::fail('The failed invalidation was swallowed.');
        } catch (StorefrontCacheFailure $e) {
            self::assertSame($this->cache->failure, $e);
        }
        self::assertCount(1, $this->indexer->indexed);
    }

    /**
     * The gross price and the history do not change in a reconciliation, and the index holds neither the rate nor the net.
     */
    public function testATaxReconciliationIsHandledWithoutAskingCatalogOrReindexing(): void
    {
        $this->consumer()(new VariantPriceChanged(self::VARIANT, PriceChangeSource::TaxReconciliation, new \DateTimeImmutable()));

        self::assertSame([], $this->catalog->asked);
        self::assertSame([], $this->indexer->indexed);
        self::assertSame([], $this->cache->calls);
    }

    public function testAVariantUnknownToCatalogIsHandledWithoutReindexingOrInvalidating(): void
    {
        $this->consumer()(new VariantPriceChanged('0192f0c4-7c1a-7c4e-9a6e-0000000000ee', PriceChangeSource::Staff, new \DateTimeImmutable()));

        self::assertSame([], $this->offers->asked);
        self::assertSame([], $this->indexer->indexed);
        self::assertSame([], $this->cache->calls);
    }

    public function testAProductThatIsNotInTheDatabaseIsHandledWithoutWriting(): void
    {
        $this->consumer()(new VariantPriceChanged(self::VARIANT_OF_A_MISSING_PRODUCT, PriceChangeSource::Staff, new \DateTimeImmutable()));

        self::assertSame([], $this->indexer->indexed);
    }

    public function testASeedChangeIsHandledWithoutAskingCatalogOrReindexing(): void
    {
        $this->consumer()(new VariantPriceChanged(self::VARIANT, PriceChangeSource::Seed, new \DateTimeImmutable()));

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
            $this->consumer()(new VariantPriceChanged(self::VARIANT, PriceChangeSource::Staff, new \DateTimeImmutable()));
            self::fail('The transient failure was swallowed.');
        } catch (\Throwable $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame(['product:'.self::PRODUCT], $this->cache->calls);
    }

    public function testAPermanentFailureOfTheIndexIsNotRetriedAndThePagesAreInvalidated(): void
    {
        $failure = $this->failIndex(new SearchIndexError('Mapping rejected.'));

        try {
            $this->consumer()(new VariantPriceChanged(self::VARIANT, PriceChangeSource::Staff, new \DateTimeImmutable()));
            self::fail('The permanent failure was swallowed.');
        } catch (UnrecoverableMessageHandlingException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
        self::assertSame(['product:'.self::PRODUCT], $this->cache->calls);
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

    private function consumer(): RefreshProductOnPriceChange
    {
        $source = new InMemoryProductSearchSource([
            new ProductSearchSnapshot(self::PRODUCT, 'Kurtka', 'kurtka', '', self::CATEGORY, [], [[self::CATEGORY]], null, ['Odzież'], [], [['id' => self::VARIANT, 'values' => []]], ProductStatus::Published, 0, 1),
        ]);

        return new RefreshProductOnPriceChange(
            $this->catalog->queryBus(),
            new ProductIndexing($source, $this->offers, $this->indexer, new ProductDocumentBuilder(), new FixedCatalogClock()),
            $this->cache,
        );
    }
}
