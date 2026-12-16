<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Storefront;

use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\Storefront\FlushListingPurges;
use App\Catalog\Infrastructure\Storefront\FlushListingPurgesHandler;
use App\Catalog\Infrastructure\Storefront\ListingPurges;
use App\Catalog\Infrastructure\SystemClock;
use App\Shared\Infrastructure\Http\Cache\HttpStorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The invalidation of a product change on real Postgres and Redis (docs/features/frontend-cache/spec.md, F8 and F9):
 * the pages of the product at once, the listings of its categories, their ancestors and the categories it left in one
 * delayed flush per window. Varnish is a spy here; its requests are tested in HttpStorefrontCacheTest.
 */
final class StorefrontListingInvalidationTest extends KernelTestCase
{
    private const string PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';

    private SpyStorefrontCache $cache;
    private Category $shoes;
    private Category $running;
    private Category $winter;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->cache = new SpyStorefrontCache();
        self::getContainer()->set(HttpStorefrontCache::class, $this->cache);
        $this->redis()->del(ListingPurges::PENDING, ListingPurges::WINDOW, ListingPurges::TAKEN);

        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $categories = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $this->shoes = CategoryFactory::createOne(['slug' => 'buty']);
        $this->running = CategoryFactory::createOne(['slug' => 'biegowe', 'parent' => $this->shoes]);
        $this->winter = CategoryFactory::createOne(['slug' => 'zima']);
        foreach ([$this->shoes, $this->running, $this->winter] as $category) {
            $categories->save($category);
        }
        new DoctrineProductRepository($entityManager)->save(ProductFactory::createOne([
            'id' => self::PRODUCT,
            'mainCategory' => $this->running,
        ]), null, null, new \DateTimeImmutable());
    }

    protected function tearDown(): void
    {
        $this->redis()->del(ListingPurges::PENDING, ListingPurges::WINDOW, ListingPurges::TAKEN);
        parent::tearDown();
    }

    public function testAChangeDropsThePagesAtOnceAndTheListingsOfItsCategoriesTheirAncestorsAndThoseItLeftInOneFlush(): void
    {
        $storefront = $this->storefront();

        $storefront->invalidateProducts([strtoupper(self::PRODUCT)], [$this->winter->id()->toString()]);
        $storefront->invalidateProducts([self::PRODUCT]);

        $page = 'tags:product-'.self::PRODUCT.' product-page-'.$this->publicId();
        self::assertSame([$page, $page], $this->cache->calls);
        $flushes = $this->scheduled()->getSent();
        self::assertCount(1, $flushes, 'one flush per window');
        self::assertInstanceOf(FlushListingPurges::class, $flushes[0]->getMessage());
        self::assertSame(30_000, $flushes[0]->last(DelayStamp::class)?->getDelay());

        $this->flush();

        self::assertCount(3, $this->cache->calls);
        self::assertEqualsCanonicalizing([
            'category-'.$this->shoes->id()->toString(), 'listing-buty',
            'category-'.$this->running->id()->toString(), 'listing-buty/biegowe',
            'category-'.$this->winter->id()->toString(), 'listing-zima',
        ], explode(' ', substr($this->cache->calls[2], \strlen('tags:'))));
        self::assertSame(0, $this->redis()->sCard(ListingPurges::PENDING) + $this->redis()->sCard(ListingPurges::TAKEN));
    }

    public function testAChangeAfterTheFlushOpensTheNextWindow(): void
    {
        $this->storefront()->invalidateProducts([self::PRODUCT]);
        $this->flush();
        $this->storefront()->invalidateProducts([], [$this->winter->id()->toString()]);

        self::assertCount(2, $this->scheduled()->getSent());
    }

    public function testAFailedFlushKeepsItsCategoriesForTheRetry(): void
    {
        $this->storefront()->invalidateProducts([], [$this->winter->id()->toString()]);
        $this->cache->failure = new StorefrontCacheFailure('The Varnish purge failed: HTTP 503.');
        try {
            $this->flush();
            self::fail('The failure must reach the retry strategy.');
        } catch (StorefrontCacheFailure) {
        }

        $this->cache->failure = null;
        $this->flush();

        self::assertSame('tags:category-'.$this->winter->id()->toString().' listing-zima', $this->cache->calls[1]);
        self::assertSame(0, $this->redis()->sCard(ListingPurges::TAKEN));
    }

    public function testAWindowWhoseFlushWasNotScheduledIsOpenedAgainByTheRetry(): void
    {
        $bus = new class implements MessageBusInterface {
            public bool $fail = true;
            public int $sent = 0;

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if ($this->fail) {
                    throw new TransportException('The database is gone.');
                }
                ++$this->sent;

                return new Envelope($message, $stamps);
            }
        };
        $listings = new ListingPurges($this->redis(), $bus, 30_000);
        try {
            $listings->add([$this->winter->id()->toString()]);
            self::fail('The failure must reach the retry strategy.');
        } catch (TransportException) {
        }

        $bus->fail = false;
        $listings->add([$this->winter->id()->toString()]);

        self::assertSame(1, $bus->sent);
    }

    private function publicId(): int
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $number = $entityManager->getConnection()->fetchOne('SELECT public_id FROM catalog_product WHERE id = ?', [self::PRODUCT]);
        self::assertIsInt($number);

        return $number;
    }

    private function storefront(): StorefrontCatalogCache
    {
        $storefront = self::getContainer()->get(StorefrontCatalogCache::class);
        self::assertInstanceOf(StorefrontCatalogCache::class, $storefront);

        return $storefront;
    }

    private function flush(): void
    {
        $handler = self::getContainer()->get(FlushListingPurgesHandler::class);
        self::assertInstanceOf(FlushListingPurgesHandler::class, $handler);
        $handler(new FlushListingPurges());
    }

    private function scheduled(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.scheduled');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function redis(): \Redis
    {
        $redis = self::getContainer()->get('rate_limiter.redis_connection');
        self::assertInstanceOf(\Redis::class, $redis);

        return $redis;
    }
}
