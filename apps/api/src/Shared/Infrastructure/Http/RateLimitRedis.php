<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * The one connection to the Redis of the rate limiters (service rate_limiter.redis_connection, config/packages/lock.yaml;
 * spec: docs/features/api-runtime/spec.md, R4 and D6), shared by the locks of the keys (RateLimitLockFactory) and the
 * counters (pool cache.rate_limiter). Persistent (`persistent=1` in the DSN): a PHP thread keeps it between its
 * requests, so a write of the cart opens no connection to Redis (#992). Not lazy: a failed lazy connection of Symfony
 * in a process that keeps state between requests crashed FrankenPHP (`zend_mm_heap corrupted`, report
 * docs/reports/perf-4-persistent-connections-2026-11-30.md, §6.2).
 *
 * The container creates it only when a route with a limit gets its limiter from the locator of RateLimitSubscriber,
 * never on a route without a limit. A connection that fails is a `warning` of the `cache` channel and
 * RateLimitLockUnavailable, which RateLimitSubscriber answers by letting the request through without a limit (fail
 * open, D7 of HARDENING), as a failed lock.
 */
final class RateLimitRedis
{
    private function __construct()
    {
    }

    /**
     * @throws RateLimitLockUnavailable no connection within the timeouts of the DSN (logged)
     */
    public static function connect(string $dsn, LoggerInterface $warnings): \Redis
    {
        try {
            $redis = RedisAdapter::createConnection($dsn, ['lazy' => false]);
        } catch (\Exception $failure) {
            $warnings->warning('Failed to take the lock of the rate limit: no connection to Redis; the request passes without a limit.', ['exception' => $failure]);

            throw RateLimitLockUnavailable::noConnection($failure);
        }
        \assert($redis instanceof \Redis);

        return $redis;
    }
}
