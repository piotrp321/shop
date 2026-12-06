<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The listings of categories are purged in groups (docs/features/frontend-cache/spec.md, F7): a changed product adds
 * the tags of its categories to a set in the Redis of the API, and the first tag of a window schedules
 * FlushListingPurges after $windowMs, which purges the whole set in Varnish once and once more after the second purge
 * delay. A category changed many times in the window is purged once. The flag of the window expires with it, so a
 * lost flush leaves the set to the next window.
 */
final readonly class ListingPurges
{
    public const string PENDING = 'storefront:listing-purges';
    public const string WINDOW = 'storefront:listing-purges:window';
    public const string TAKEN = 'storefront:listing-purges:taken';

    public function __construct(
        #[Autowire(service: 'rate_limiter.redis_connection')] private \Redis $redis,
        #[Autowire(service: 'indexing.bus')] private MessageBusInterface $bus,
        private int $windowMs = 30000,
    ) {
    }

    /**
     * @param list<string> $categoryIds
     *
     * @throws \RedisException when Redis does not answer; the caller's message is retried
     */
    public function add(array $categoryIds): void
    {
        if ([] === $categoryIds) {
            return;
        }
        $this->redis->sAdd(self::PENDING, ...array_map(CacheTags::category(...), $categoryIds));
        if (true === $this->redis->set(self::WINDOW, '1', ['nx', 'px' => $this->windowMs])) {
            $this->bus->dispatch(new FlushListingPurges(), [new DelayStamp($this->windowMs)]);
        }
    }

    /**
     * The tags waiting now, moved atomically to a set of their own (with those of a flush that failed before done()),
     * so a tag added from here on stays for the next window. The flag goes first, so such a tag opens that window.
     *
     * @return list<string>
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
     * The taken tags are purged. Only these leave the set: another flush may have taken more in the meantime.
     *
     * @param list<string> $tags what take() returned
     */
    public function done(array $tags): void
    {
        if ([] !== $tags) {
            $this->redis->sRem(self::TAKEN, ...$tags);
        }
    }
}
