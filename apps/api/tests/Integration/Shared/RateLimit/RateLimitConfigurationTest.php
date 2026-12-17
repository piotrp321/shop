<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\RateLimit;

use App\Shared\Infrastructure\Http\RateLimitLockFactory;
use App\Shared\Infrastructure\Http\RateLimitRedis;
use Monolog\Handler\FingersCrossedHandler;
use Monolog\Handler\StreamHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Sentry\Monolog\LogToSentryIssueHandler;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The limits and the pool as the `prod` and `dev` containers are built from config/ (spec:
 * docs/features/hardening/spec.md, D1, D5 and D7; docs/features/abuse-limits/spec.md, D1 and D3; docs/features/post-sale/spec.md, D4): sliding windows with
 * the values of the specifications, each locking its key in the Redis of the counters over the one connection of the
 * limiters (docs/features/api-runtime/spec.md, D6) with timeouts of 50 ms, high limits for the compose stack and the E2E tests (every request of the
 * store comes from one address there), and in `prod` the warnings of the `cache` channel (a failing pool) on stderr
 * as JSON, outside the `fingers_crossed` buffer that keeps only the logs of failed requests.
 *
 * Each test runs in its own process: the compiled container of an environment would stay in the memory of the suite.
 */
#[RunTestsInSeparateProcesses]
final class RateLimitConfigurationTest extends TestCase
{
    /**
     * The pool as the limiters see it: the Sentry bundle decorates every cache pool for its spans (cache tracing), so
     * the definition of cache.rate_limits itself is the inner service of the decorator.
     */
    private const string POOL = 'cache.rate_limits.traceable';

    private const string LOCK_FACTORY = 'rate_limiter.lock_factory';
    private const string CONNECTION = 'rate_limiter.redis_connection';
    private const string DSN = 'redis://api:%env(urlencode:REDIS_API_PASSWORD)%@%env(REDIS_HOST)%:6379?timeout=0.05&read_timeout=0.05&persistent=1';

    /** @var array<string, array<string, Definition>> */
    private static array $definitions = [];

    public function testTheProductionLimitsAreTheOnesOfTheSpecification(): void
    {
        self::assertSame(
            [
                'discount_preview' => ['policy' => 'sliding_window', 'limit' => 20, 'interval' => '15 minutes'],
                'guest_cart_create' => ['policy' => 'sliding_window', 'limit' => 30, 'interval' => '15 minutes'],
                'guest_cart_write' => ['policy' => 'sliding_window', 'limit' => 300, 'interval' => '15 minutes'],
                'invoice_download' => ['policy' => 'sliding_window', 'limit' => 60, 'interval' => '15 minutes'],
                'invoice_resend' => ['policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 hour'],
                'order_placement' => ['policy' => 'sliding_window', 'limit' => 10, 'interval' => '15 minutes'],
                'payment_start' => ['policy' => 'sliding_window', 'limit' => 20, 'interval' => '15 minutes'],
                'payment_webhook' => ['policy' => 'sliding_window', 'limit' => 300, 'interval' => '1 minute'],
                'return_request' => ['policy' => 'sliding_window', 'limit' => 10, 'interval' => '1 hour'],
                'review_write' => ['policy' => 'sliding_window', 'limit' => 10, 'interval' => '1 hour'],
            ],
            self::limits('prod'),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function environmentsWithRedis(): iterable
    {
        yield 'prod' => ['prod'];
        yield 'dev' => ['dev'];
    }

    #[DataProvider('environmentsWithRedis')]
    public function testEveryLimiterLocksItsKeyAndKeepsItsStateInTheRateLimiterPool(string $environment): void
    {
        $definitions = self::definitions($environment);
        $limiters = array_keys(self::limits($environment));
        self::assertNotEmpty($limiters);
        foreach ($limiters as $name) {
            $limiter = $definitions['limiter.'.$name];
            self::assertEquals(new Reference(self::LOCK_FACTORY), $limiter->getArgument(2), $name.' locks its key');
            $storage = $limiter->getArgument(1);
            self::assertInstanceOf(Reference::class, $storage);
            self::assertEquals([new Reference(self::POOL)], $definitions[(string) $storage]->getArguments(), $name.' stores in cache.rate_limits');
        }
    }

    #[DataProvider('environmentsWithRedis')]
    public function testTheLocksAndTheCountersShareOneConnectionThatIsNotLazy(string $environment): void
    {
        $definitions = self::definitions($environment);
        $factory = $definitions[self::LOCK_FACTORY];
        self::assertSame(RateLimitLockFactory::class, $factory->getClass());
        self::assertEquals([new Reference(self::CONNECTION), new Reference('monolog.logger.cache')], $factory->getArguments(), 'the locks warn in the cache channel');

        $pool = $definitions[self::POOL.'.inner'];
        self::assertSame(RedisAdapter::class, $pool->getClass());
        self::assertEquals(new Reference(self::CONNECTION), $pool->getArgument(0), 'the counters use the connection of the locks, not one of their own');

        // One connection created by RateLimitRedis (a failure of it is fail open), never the lazy proxy of Symfony
        // (docs/features/api-runtime/spec.md, D6): no `lazy` option, no other service connecting to the DSN.
        $connection = $definitions[self::CONNECTION];
        self::assertSame([RateLimitRedis::class, 'connect'], $connection->getFactory());
        self::assertEquals([self::DSN, new Reference('monolog.logger.cache')], $connection->getArguments(), 'the DSN and timeouts of the limiters');
        $connectingToTheDsn = array_keys(array_filter($definitions, static fn (Definition $definition): bool => \in_array(self::DSN, $definition->getArguments(), true)));
        self::assertSame([self::CONNECTION], $connectingToTheDsn, 'one service connects to the Redis of the limiters');
    }

    public function testTheDevelopmentLimitsAreHighEnoughForTheE2eTests(): void
    {
        $limits = self::limits('dev');

        self::assertSame(['discount_preview', 'guest_cart_create', 'guest_cart_write', 'invoice_download', 'invoice_resend', 'order_placement', 'payment_start', 'payment_webhook', 'return_request', 'review_write'], array_keys($limits));
        foreach ($limits as $name => $limit) {
            self::assertGreaterThanOrEqual(10_000, $limit['limit'], $name);
        }
    }

    public function testInProductionTheWarningsOfTheCacheChannelGoToStderrOutsideTheBuffer(): void
    {
        $definitions = self::definitions('prod');
        $cacheHandlers = self::handlersOf($definitions, 'monolog.logger.cache');

        self::assertCount(1, $cacheHandlers, 'the cache channel has one handler');
        $handler = $definitions[$cacheHandlers[0]];
        self::assertSame(StreamHandler::class, $handler->getClass());
        self::assertSame('php://stderr', $handler->getArgument(0));
        self::assertSame('warning', $handler->getArgument(1), 'from the level warning up');
        self::assertContains(['setFormatter', 'monolog.formatter.json'], self::calls($handler), 'JSON lines');

        $appHandlers = self::handlersOf($definitions, 'monolog.logger');
        self::assertNotContains($cacheHandlers[0], $appHandlers, 'the other channels do not use it');
        // Next to it, the handler of the errors for Sentry (config/packages/monolog.yaml), which keeps nothing.
        self::assertSame([FingersCrossedHandler::class, LogToSentryIssueHandler::class], array_values(array_unique(array_map(static fn (string $id): ?string => $definitions[$id]->getClass(), $appHandlers))), 'the other channels keep the buffer');
    }

    /**
     * @return array<string, array{policy: mixed, limit: mixed, interval: mixed}>
     */
    private static function limits(string $environment): array
    {
        $limits = [];
        foreach (self::definitions($environment) as $id => $definition) {
            if (str_starts_with($id, 'limiter.') && $definition->hasTag('rate_limiter')) {
                $config = $definition->getArgument(0);
                self::assertIsArray($config);
                $limits[substr($id, \strlen('limiter.'))] = ['policy' => $config['policy'], 'limit' => $config['limit'], 'interval' => $config['interval']];
            }
        }
        ksort($limits);

        return $limits;
    }

    /**
     * @param array<string, Definition> $definitions
     *
     * @return list<string> the ids of the handlers pushed to the logger
     */
    private static function handlersOf(array $definitions, string $logger): array
    {
        $handlers = [];
        foreach (self::calls($definitions[$logger]) as [$method, $reference]) {
            if ('pushHandler' === $method) {
                $handlers[] = $reference;
            }
        }

        return $handlers;
    }

    /**
     * @return list<array{string, string}> the method calls of the definition: the method and its first argument as a string
     *                                     (the id of a reference)
     */
    private static function calls(Definition $definition): array
    {
        $calls = [];
        foreach ($definition->getMethodCalls() as $call) {
            self::assertIsArray($call);
            [$method, $arguments] = $call + [1 => []];
            self::assertIsString($method);
            self::assertIsArray($arguments);
            $first = $arguments[0] ?? '';
            $calls[] = [$method, $first instanceof Reference ? (string) $first : (\is_scalar($first) ? (string) $first : get_debug_type($first))];
        }

        return $calls;
    }

    /**
     * @return array<string, Definition>
     */
    private static function definitions(string $environment): array
    {
        return self::$definitions[$environment] ??= ConfigurationOfEnvironment::definitions($environment);
    }
}
