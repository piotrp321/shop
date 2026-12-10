<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Storefront;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The grouped purges of the category listings (docs/features/frontend-cache/spec.md, F9): a changed product adds its
 * categories to a set in the Redis of the API, and the first category of a window schedules FlushListingPurges after
 * $windowMs (`SET NX PX`), which purges the listings of the whole set once (and once more after the second purge
 * delay). A category changed many times in a window is purged once. The flag of the window expires with it, so after
 * a lost flush the next category opens a window that takes the whole set.
 */
final readonly class ListingPurges
{
    public const string PENDING = 'storefront:listing-purges';
    public const string WINDOW = 'storefront:listing-purges:window';
    public const string TAKEN = 'storefront:listing-purges:taken';

    public function __construct(
        #[Autowire(service: 'rate_limiter.redis_connection')] private \Redis $redis,
        #[Autowire(service: 'indexing.bus')] private MessageBusInterface $bus,
        private int $windowMs,
    ) {
    }

    /**
     * @param list<string> $categoryIds UUIDs in lower case
     *
     * @throws \RedisException when Redis does not answer; the caller's message is retried
     */
    public function add(array $categoryIds): void
    {
        if ([] === $categoryIds) {
            return;
        }
        $this->redis->sAdd(self::PENDING, ...$categoryIds);
        if (true === $this->redis->set(self::WINDOW, '1', ['nx', 'px' => $this->windowMs])) {
            try {
                $this->bus->dispatch(new FlushListingPurges(), [new DelayStamp($this->windowMs)]);
            } catch (\Throwable $e) {
                // A window without its flush would hold the set until another change; the retry opens it again.
                $this->redis->del(self::WINDOW);
                throw $e;
            }
        }
    }

    /**
     * The categories waiting now, moved atomically to a set of their own (with those of a flush that failed before
     * done()), so a category added from here on waits for the next window. The flag goes first, so such a category
     * opens that window.
     *
     * @return list<string>
     *
     * @throws \RedisException
     */
    public function take(): array
    {
        $this->redis->del(self::WINDOW);
        $this->redis->multi();
        $this->redis->sUnionStore(self::TAKEN, self::TAKEN, self::PENDING);
        $this->redis->del(self::PENDING);
        $this->redis->exec();

        $members = $this->redis->sMembers(self::TAKEN);

        return \is_array($members) ? array_map(strval(...), $members) : [];
    }

    /**
     * The taken categories are purged. Only these leave the set: another flush may have taken more in the meantime.
     *
     * @param list<string> $categoryIds what take() returned
     *
     * @throws \RedisException
     */
    public function done(array $categoryIds): void
    {
        if ([] !== $categoryIds) {
            $this->redis->sRem(self::TAKEN, ...$categoryIds);
        }
    }
}
