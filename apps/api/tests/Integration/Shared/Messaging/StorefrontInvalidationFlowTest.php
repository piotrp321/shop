<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Messaging;

use App\Catalog\Application\Command\CreateCategory;
use App\Catalog\Application\Command\MoveCategory;
use App\Shared\Infrastructure\Http\Cache\HttpStorefrontCache;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The route of the category tree events on real infrastructure: outbox (Postgres) → relay → RabbitMQ → the consumer
 * of Catalog → StorefrontCache (a spy here).
 */
final class StorefrontInvalidationFlowTest extends MessagingKernelTestCase
{
    private SpyStorefrontCache $cache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cache = new SpyStorefrontCache();
        self::getContainer()->set(HttpStorefrontCache::class, $this->cache);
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
