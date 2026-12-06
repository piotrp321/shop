<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Infrastructure;

use App\Catalog\Application\Query\ProductPageKeys;
use App\Pricing\Domain\Promotion\PromotionPriceChangeSource;
use App\Pricing\Domain\Promotion\PromotionPricesChanged;
use App\Pricing\Infrastructure\Storefront\InvalidateStorefrontOnPromotionChange;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use App\Tests\Support\InMemory\InMemoryCatalogVariants;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use App\Tests\Support\ListingPurgesDouble;
use PHPUnit\Framework\TestCase;

final class InvalidateStorefrontOnPromotionChangeTest extends TestCase
{
    use ListingPurgesDouble;

    private const string PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-000000000001';

    private SpyStorefrontCache $cache;

    protected function setUp(): void
    {
        $this->cache = new SpyStorefrontCache();
    }

    public function testInvalidatesTheProductAndItsSlugAndQueuesTheListingsOfItsCategories(): void
    {
        $keys = [self::PRODUCT => new ProductPageKeys(self::PRODUCT, 'kurtka-puchowa', ['0192f0c4-7c1a-7c4e-9a6e-0000000000c1'])];

        $this->consumer($keys)(new PromotionPricesChanged(self::PRODUCT, PromotionPriceChangeSource::Promotion, new \DateTimeImmutable()));

        self::assertSame(['tags:product-'.self::PRODUCT.' product-slug-kurtka-puchowa'], $this->cache->calls);
        self::assertSame(['category-0192f0c4-7c1a-7c4e-9a6e-0000000000c1'], $this->listed);
    }

    public function testAProductUnknownToCatalogIsInvalidatedByItsIdOnly(): void
    {
        $this->consumer()(new PromotionPricesChanged(self::PRODUCT, PromotionPriceChangeSource::Promotion, new \DateTimeImmutable()));

        self::assertSame(['tags:product-'.self::PRODUCT], $this->cache->calls);
        self::assertSame([], $this->listed);
    }

    public function testASeedChangeIsHandledWithoutInvalidating(): void
    {
        $this->consumer()(new PromotionPricesChanged(self::PRODUCT, PromotionPriceChangeSource::Seed, new \DateTimeImmutable()));

        self::assertSame([], $this->cache->calls);
    }

    public function testAFailedInvalidationIsRethrownForTheRetries(): void
    {
        $this->cache->failure = new StorefrontCacheFailure('The Varnish purge failed: HTTP 503.');

        $this->expectExceptionObject($this->cache->failure);

        $this->consumer()(new PromotionPricesChanged(self::PRODUCT, PromotionPriceChangeSource::Promotion, new \DateTimeImmutable()));
    }

    /**
     * @param array<string, ProductPageKeys> $pageKeys
     */
    private function consumer(array $pageKeys = []): InvalidateStorefrontOnPromotionChange
    {
        return new InvalidateStorefrontOnPromotionChange((new InMemoryCatalogVariants(pageKeys: $pageKeys))->queryBus(), $this->cache, $this->listingPurges());
    }
}
