<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Cache;

use App\Ordering\Application\Port\OrderQueueCache;
use App\Shared\Domain\BoundedCount;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The pool cache.order_queues (config/packages/framework.yaml: Redis over rate_limiter.redis_connection, 300 s), one
 * key per queue, no invalidation. The pool is taken only when a queue is asked for: the connection fails on its
 * creation (RateLimitRedis), which is a warning here and a count without the cache. A failed read or write of the
 * pool is the pool's own warning and a count without it too.
 */
final readonly class RedisOrderQueueCache implements OrderQueueCache
{
    /** A new shape of the cached value gets a new version, so an old value is never read as the new one. */
    private const string VERSION = 'v1.';

    /**
     * @param \Closure(): CacheInterface $pool
     */
    public function __construct(
        #[AutowireServiceClosure('cache.order_queues')] private \Closure $pool,
        #[Autowire(service: 'monolog.logger.cache')] private LoggerInterface $warnings,
    ) {
    }

    public function get(string $queue, \Closure $count): BoundedCount
    {
        try {
            $pool = ($this->pool)();
        } catch (\Throwable $failure) {
            $this->warnings->warning('The cache of the order queues is unavailable; the queue is counted without it.', ['exception' => $failure]);

            return $count();
        }

        return $pool->get(self::VERSION.$queue, static fn (): BoundedCount => $count());
    }
}
