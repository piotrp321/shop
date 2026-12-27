<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * The one connection to the Redis of the rate limiters (service rate_limiter.redis_connection, config/packages/lock.yaml;
 * spec: docs/features/api-runtime/spec.md, R4 and D6), shared by the locks of the keys (RateLimitLockFactory) and the
 * counters (pool cache.rate_limits). Persistent (`persistent=1` in the DSN): a PHP thread keeps it between its
 * requests, so a write of the cart opens no connection to Redis (#992). Not lazy: a failed lazy connection of Symfony
 * in a process that keeps state between requests crashed FrankenPHP (`zend_mm_heap corrupted`, report
 * docs/reports/perf-4-persistent-connections-2026-11-30.md, §6.2).
 *
 * The container creates it only when a route with a limit gets its limiter from the locator of RateLimitGate,
 * never on a route without a limit. A connection that fails is a `warning` of the `cache` channel and
 * RateLimitLockUnavailable, which RateLimitGate answers by letting the request through without a limit (fail
 * open, D7 of HARDENING), as a failed lock.
 *
 * A connection that fails later is opened again by the reset of the services (ReopeningRedis).
 *
 * The API is the user `api` of the ACL of Redis, which reaches only the keys under KEY_PREFIX (the sessions of the store
 * are another user's): the connection adds the prefix to every key, so no caller writes it.
 */
final class RateLimitRedis
{
    public const string KEY_PREFIX = 'api:';

    private function __construct()
    {
    }

    /**
     * @throws RateLimitLockUnavailable no connection within the timeouts of the DSN (logged)
     */
    public static function connect(string $dsn, LoggerInterface $warnings): ReopeningRedis
    {
        try {
            $redis = RedisAdapter::createConnection($dsn, ['lazy' => false, 'class' => ReopeningRedis::class]);
            \assert($redis instanceof ReopeningRedis);
            $redis->setOption(\Redis::OPT_PREFIX, self::KEY_PREFIX);
        } catch (\Exception $failure) {
            $warnings->warning('No connection to the Redis of the rate limiters.', ['exception' => $failure]);

            throw RateLimitLockUnavailable::noConnection($failure);
        }

        return $redis;
    }
}
