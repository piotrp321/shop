<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Messaging;

use App\Catalog\Application\Command\CreateCategory;
use App\Catalog\Application\Command\MoveCategory;
use App\Catalog\Application\Event\ProductChanged;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\StockChangeSource;
use App\Inventory\Domain\Stock\StockLevelChanged;
use App\Pricing\Domain\Price\PriceChangeSource;
use App\Pricing\Domain\Price\VariantPriceChanged;
use App\Shared\Infrastructure\Http\Cache\HttpStorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * The route of the price, stock level and product change events on real infrastructure: outbox (Postgres) → relay →
 * RabbitMQ (JSON, so the enums travel as their values) → the consumers of Pricing, Inventory and Catalog →
 * StorefrontCache (a spy here).
 */
final class StorefrontInvalidationFlowTest extends MessagingKernelTestCase
{
    use Factories;

    private SpyStorefrontCache $cache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cache = new SpyStorefrontCache();
        self::getContainer()->set(HttpStorefrontCache::class, $this->cache);
    }

    public function testAPriceChangeAndALevelChangeInvalidateTheProductOfTheVariant(): void
    {
        [$productId, $variantId, $slug] = $this->catalogProduct();
        $this->publisher()->publish(
            new VariantPriceChanged($variantId, PriceChangeSource::Staff, new \DateTimeImmutable()),
            new StockLevelChanged($variantId, AvailabilityLevel::LowStock, StockChangeSource::System, new \DateTimeImmutable(), AvailabilityLevel::OutOfStock),
        );

        $this->consumeOutboxAndEvents(4);

        $tags = 'tags:product-'.$productId.' product-slug-'.$slug;
        self::assertSame([$tags, $tags], $this->cache->calls);
        self::assertSame(0, $this->rows('failed'));
    }

    public function testAProductChangeInvalidatesTheProductAndItsSlug(): void
    {
        [$productId] = $this->catalogProduct();
        $this->publisher()->publish(new ProductChanged($productId, 'kurtka-puchowa', new \DateTimeImmutable()));

        $this->consumeOutboxAndEvents(2);

        self::assertSame(['tags:product-'.$productId.' product-slug-kurtka-puchowa'], $this->cache->calls);
        self::assertSame(0, $this->rows('failed'));
    }

    /**
     * A change of the tree reaches the menu, the breadcrumbs and the listings of the whole catalog: one purge and one
     * revalidation of the tag `catalog` per event (decision of the spec: a rare change, so no tags per category).
     */
    public function testACategoryTreeChangeInvalidatesTheCatalogOncePerEvent(): void
    {
        $this->commandBus()->dispatch(new CreateCategory('00000000-0000-4000-8000-0000000000c1', 'Zima', 'zima-c1', null));
        $this->commandBus()->dispatch(new MoveCategory('00000000-0000-4000-8000-0000000000c1', 1, null, 0));

        $this->consumeOutboxAndEvents(4);

        self::assertSame(['tags:catalog', 'tags:catalog'], $this->cache->calls);
        self::assertSame(0, $this->eventsInQueue());
        self::assertSame(0, $this->rows('failed'));
    }

    /**
     * A failed invalidation goes through the retries of `events` (2 ms, then 6, 18 ms … in the test kernel) and succeeds on a retry.
     */
    public function testAFailedInvalidationOfAProductChangeIsRetried(): void
    {
        [$productId] = $this->catalogProduct();
        $this->cache->failure = new StorefrontCacheFailure('The Varnish purge failed: HTTP 503.');
        $this->publisher()->publish(new ProductChanged($productId, 'kurtka-puchowa', new \DateTimeImmutable()));

        $this->consumeOutboxAndEvents(2);

        self::assertSame(0, $this->rows('failed'));
        // The retry comes back to the queue after its delay (2 ms ±10 %).
        $this->awaitEventsInQueue(1);
        self::assertSame(1, $this->eventsInQueue());

        $this->cache->failure = null;
        $this->consume('events');

        $tags = 'tags:product-'.$productId.' product-slug-kurtka-puchowa';
        self::assertSame([$tags, $tags], $this->cache->calls);
        self::assertSame(0, $this->eventsInQueue());
        self::assertSame(0, $this->rows('failed'));
    }

    public function testSeedEventsAreAckedWithoutInvalidation(): void
    {
        [, $variantId] = $this->catalogProduct();
        $this->publisher()->publish(
            new VariantPriceChanged($variantId, PriceChangeSource::Seed, new \DateTimeImmutable()),
            new StockLevelChanged($variantId, AvailabilityLevel::InStock, StockChangeSource::Seed, new \DateTimeImmutable(), AvailabilityLevel::OutOfStock),
        );

        $this->consumeOutboxAndEvents(4);

        self::assertSame([], $this->cache->calls);
        self::assertSame(0, $this->eventsInQueue());
        self::assertSame(0, $this->rows('failed'));
    }

    /**
     * @return array{string, string, string} the product id, the id of its first variant and its slug
     */
    private function catalogProduct(): array
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager)->save($category);
        $product = ProductFactory::createOne(['mainCategory' => $category]);
        new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable());

        return [$product->id()->toString(), $product->variants()->toList()[0]->id()->toString(), $product->slug()->value()];
    }

    private function commandBus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    private function consumeOutboxAndEvents(int $messages): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('messenger:consume'));
        $tester->execute(['receivers' => ['outbox', 'events'], '--limit' => $messages, '--time-limit' => 10, '--sleep' => 0.05]);
        $tester->assertCommandIsSuccessful();
    }
}
