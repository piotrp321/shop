<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Cache;

use App\Shared\Infrastructure\Http\Cache\FlushListingPurges;
use App\Shared\Infrastructure\Http\Cache\ListingPurges;
use App\Tests\Support\InMemory\RecordingMessageBus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The window of the grouped purges of the listings on a real Redis (docs/features/frontend-cache/spec.md, F7).
 */
final class ListingPurgesTest extends TestCase
{
    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-0000000000c1';
    private const string OTHER_CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-0000000000c2';
    private const string LATE_CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-0000000000c3';

    private \Redis $redis;

    private RecordingMessageBus $bus;

    protected function setUp(): void
    {
        $this->bus = new RecordingMessageBus();
        $this->redis = new \Redis();
        $this->redis->connect((string) getenv('REDIS_HOST'), 6379, 2.0);
        $this->redis->auth((string) getenv('REDIS_PASSWORD'));
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    public function testTheFirstTagOfAWindowSchedulesOneFlushAndEveryTagOfTheWindowIsTakenOnce(): void
    {
        $purges = $this->purges(30000);

        $purges->add([self::CATEGORY, self::OTHER_CATEGORY]);
        $purges->add([self::CATEGORY]);

        self::assertCount(1, $this->bus->dispatchedOf(FlushListingPurges::class));
        self::assertCount(1, $this->bus->dispatched);
        self::assertSame(30000, $this->bus->envelopes[0]->last(DelayStamp::class)?->getDelay());
        $taken = $purges->take();
        sort($taken);
        self::assertSame(['category-'.self::CATEGORY, 'category-'.self::OTHER_CATEGORY], $taken);
    }

    /**
     * A tag added after take() waits for the next window, which it opens; the taken tags stay until done(), so a flush
     * that failed is retried with them.
     */
    public function testATagAddedAfterTakeOpensTheNextWindowAndTakenTagsStayUntilDone(): void
    {
        $purges = $this->purges(30000);
        $purges->add([self::CATEGORY]);
        self::assertSame(['category-'.self::CATEGORY], $purges->take());

        $purges->add([self::LATE_CATEGORY]);

        self::assertCount(2, $this->bus->dispatched);
        $retried = $purges->take();
        sort($retried);
        self::assertSame(['category-'.self::CATEGORY, 'category-'.self::LATE_CATEGORY], $retried);

        $purges->done($retried);
        self::assertSame([], $purges->take());
    }

    /**
     * Two flushes at once (a retried one and the next window): the one that ends first removes only its own tags, so
     * those the other took stay for its retry.
     */
    public function testAFlushThatEndsRemovesOnlyTheTagsItTook(): void
    {
        $purges = $this->purges(30000);
        $purges->add([self::CATEGORY]);
        $first = $purges->take();
        $purges->add([self::LATE_CATEGORY]);
        $second = $purges->take();

        $purges->done($first);

        self::assertSame(['category-'.self::LATE_CATEGORY], $purges->take());
        self::assertContains('category-'.self::LATE_CATEGORY, $second);
    }

    public function testNoCategoryAddsNothing(): void
    {
        $this->purges(30000)->add([]);

        self::assertSame([], $this->bus->dispatched);
        self::assertSame(0, $this->redis->exists(ListingPurges::PENDING));
    }

    private function purges(int $windowMs): ListingPurges
    {
        return new ListingPurges($this->redis, $this->bus, $windowMs);
    }

    private function clean(): void
    {
        $this->redis->del(ListingPurges::PENDING, ListingPurges::WINDOW, ListingPurges::TAKEN);
    }
}
