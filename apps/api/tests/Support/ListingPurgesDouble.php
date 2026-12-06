<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Infrastructure\Http\Cache\ListingPurges;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Component\Messenger\MessageBus;

/**
 * A ListingPurges (final, so not mockable) on a stubbed Redis that records the tags added to the pending set, for unit
 * tests of the handlers that group the purges of listings. The window flag is never won, so nothing is scheduled.
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 */
trait ListingPurgesDouble
{
    /** @var list<string> the category tags added to the pending set, in order */
    private array $listed = [];

    private function listingPurges(): ListingPurges
    {
        /** @var Stub&\Redis $redis */
        $redis = $this->createStub(\Redis::class);
        $redis->method('sAdd')->willReturnCallback(function (string $key, string ...$tags): int {
            self::assertSame(ListingPurges::PENDING, $key);
            array_push($this->listed, ...$tags);

            return \count($tags);
        });
        $redis->method('set')->willReturn(false);

        return new ListingPurges($redis, new MessageBus());
    }
}
