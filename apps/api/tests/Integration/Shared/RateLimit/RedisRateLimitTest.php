<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\RateLimit;

use App\Tests\Support\Monotonic;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The rate limits on a real Redis (spec: docs/features/hardening/spec.md, D1 and D7; docs/features/abuse-limits/spec.md,
 * D1): the state is in Redis, not in the process; without Redis a request passes without a limit, and the failure is a
 * `warning` of the `cache` channel. The lock of the key is the first call to Redis: when it fails, the counter is not
 * called, so the request takes at most the timeouts of the DSN (50 ms to connect, 50 ms to read) longer. A Redis that goes
 * down while the lock is held fails the counter and the release, each a warning, and the request still passes. The
 * `test` limits (config/packages/rate_limiter.yaml).
 */
final class RedisRateLimitTest extends WebTestCase
{
    private const int ORDER_LIMIT = 10;

    /** Connect and read timeouts of the DSN, in seconds. */
    private const float DSN_TIMEOUT = 0.05;

    /** Something above the work of the request itself, in seconds. */
    private const float MARGIN = 0.5;

    /**
     * How many times a request without Redis is timed; the limit applies to the shortest. The first request of a process
     * loads thousands of classes, about a second also with a healthy Redis, and a loaded host only ever adds time, while
     * a request that waits longer for Redis does so every time (#1530).
     */
    private const int TIMED_REQUESTS = 3;

    /** How many times a Redis that goes down while the lock is held is set up at most, to time TIMED_REQUESTS of them. */
    private const int ROUNDS = 6;

    private const string LOCK_FAILED = 'Failed to take the lock of the rate limit';
    private const string CONNECTION_FAILED = 'No connection to the Redis of the rate limiters';
    private const string RELEASE_FAILED = 'Failed to release the lock of the rate limit';

    private ?string $redisHost = null;

    /** @var resource|null */
    private $silentRedis;

    private ?RedisForwarder $forwarder = null;

    protected static function getKernelClass(): string
    {
        return RedisPoolKernel::class;
    }

    protected function tearDown(): void
    {
        if (null !== $this->redisHost) {
            unset($_SERVER['REDIS_HOST'], $_ENV['REDIS_HOST']);
            putenv('REDIS_HOST='.$this->redisHost);
        }
        if (\is_resource($this->silentRedis)) {
            fclose($this->silentRedis);
        }
        $this->forwarder?->stop();
        InterruptibleStorage::$beforeFetch = null;
        parent::tearDown();
    }

    public function testTheLimitHoldsInRedisAcrossKernels(): void
    {
        $address = self::randomAddress();
        $client = $this->client();
        for ($attempt = 1; $attempt <= self::ORDER_LIMIT; ++$attempt) {
            self::assertSame(422, $this->placeFrom($client, $address));
        }

        self::ensureKernelShutdown();
        $client = $this->client();

        self::assertSame(429, $this->placeFrom($client, $address), 'a new kernel (a new process) sees the counter');
        self::assertSame(422, $this->placeFrom($client, self::randomAddress()), 'another address has a counter of its own');
    }

    public function testWithoutRedisTheRequestPassesWithoutALimitWithoutCallingTheCounterAndTheCacheChannelWarns(): void
    {
        $this->redisAt('127.0.0.1'); // nothing listens on 6379 there: the connection is refused
        $client = $this->client();
        $logs = $this->cacheLogs();

        $seconds = [];
        for ($attempt = 1; $attempt <= self::ORDER_LIMIT + 1; ++$attempt) {
            $started = Monotonic::seconds();
            self::assertSame(422, $this->placeFrom($client, '198.51.100.1'), 'the request reaches the controller');
            $seconds[] = Monotonic::seconds() - $started;
        }

        self::assertLessThan(2 * self::DSN_TIMEOUT + self::MARGIN, min($seconds));
        self::assertTrue($logs->hasWarningThatContains(self::CONNECTION_FAILED), 'the connection warns');
        self::assertFalse($logs->hasWarningThatContains('Failed to fetch key'), 'after a failed lock the counter is not read');
        self::assertFalse($logs->hasWarningThatContains('Failed to save key'), 'nor written');
        foreach ($logs->getRecords() as $record) {
            self::assertSame('cache', $record->channel);
        }
    }

    public function testASilentRedisHoldsTheRequestOnlyForTheTimeoutsOfTheDsnOnce(): void
    {
        // Accepts connections (the backlog of the socket) and never answers.
        $server = @stream_socket_server('tcp://127.0.0.1:6379', $code, $message);
        if (false === $server) {
            self::fail(\sprintf('Port 6379 of the API container is taken: %s.', $message));
        }
        $this->silentRedis = $server;
        $this->redisAt('127.0.0.1');
        $client = $this->client();
        $logs = $this->cacheLogs();

        $seconds = [];
        for ($request = 1; $request <= self::TIMED_REQUESTS; ++$request) {
            $started = Monotonic::seconds();
            self::assertSame(422, $this->placeFrom($client, '198.51.100.1'));
            $seconds[] = Monotonic::seconds() - $started;
        }

        self::assertGreaterThanOrEqual(self::DSN_TIMEOUT, min($seconds), 'the read timeout was waited for');
        self::assertLessThan(2 * self::DSN_TIMEOUT + self::MARGIN, min($seconds), 'at most the connect and the read timeout of the DSN, once');
        self::assertTrue($logs->hasWarningThatContains(self::CONNECTION_FAILED), 'the connection warns');
        self::assertFalse($logs->hasWarningThatContains('Failed to fetch key'), 'the counter is not called');
        self::assertTrue($logs->hasRecordThatPasses(static fn ($record): bool => Level::Warning === $record->level && 'cache' === $record->channel, Level::Warning));
    }

    public function testARedisThatGoesDownWhileTheLockIsHeldLetsTheRequestPassAndWarns(): void
    {
        $seconds = [];
        for ($round = 1; $round <= self::ROUNDS && \count($seconds) < self::TIMED_REQUESTS; ++$round) {
            $measured = $this->secondsWithoutTheRedisThatHeldTheLock();
            if (null !== $measured) {
                $seconds[] = $measured;
            }
        }

        self::assertNotSame([], $seconds, 'the lock was taken and the counter was read after it');
        self::assertLessThan(2 * self::DSN_TIMEOUT + self::MARGIN, min($seconds));
    }

    public function testTheLimitIsBackWithTheFirstRequestAfterRedisReturnsOnTheSameKernel(): void
    {
        // Before the kernel opens any connection: the forwarder inherits the memory of the test.
        $this->forwarder = $forwarder = RedisForwarder::start('127.0.0.1:6379', $this->realRedisHost().':6379');
        $this->redisAt('127.0.0.1');
        $client = $this->client();
        $logs = $this->cacheLogs();
        $address = self::randomAddress();
        self::assertSame(422, $this->placeFrom($client, $address));
        self::assertFalse($logs->hasWarningRecords(), 'the first request has a limit');

        $forwarder->stop();
        self::assertSame(422, $this->placeFrom($client, $address), 'without Redis the request passes');
        self::assertTrue($logs->hasWarningThatContains(self::LOCK_FAILED));

        $this->forwarder = RedisForwarder::start('127.0.0.1:6379', $this->realRedisHost().':6379');
        $statuses = [];
        for ($attempt = 1; $attempt <= 2 * self::ORDER_LIMIT; ++$attempt) {
            $statuses[] = $this->placeFrom($client, $address);
        }
        self::assertContains(429, $statuses, 'the kernel of the outage counts again');
    }

    public function testTheLockAndTheCounterOfARequestShareOneConnection(): void
    {
        $host = $_SERVER['REDIS_HOST'] ?? $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST');
        self::assertIsString($host);
        $observer = new \Redis();
        $observer->connect($host, 6379, 1.0);
        $observer->auth((string) getenv('REDIS_PASSWORD'));
        // Clients of Redis from the address of this process, by id: the healthcheck of compose (`redis-cli ping` in the
        // Redis container) connects from another address, so it does not count.
        $ownId = $observer->client('id');
        $clients = static function () use ($observer, $ownId): array {
            $list = $observer->client('list');
            self::assertIsArray($list);
            $ids = [];
            $address = null;
            foreach ($list as $entry) {
                self::assertIsArray($entry);
                self::assertIsString($entry['addr'] ?? null);
                self::assertIsNumeric($entry['id'] ?? null);
                [$ip] = explode(':', $entry['addr']);
                $ids[(int) $entry['id']] = $ip;
                if ((int) $entry['id'] === $ownId) {
                    $address = $ip;
                }
            }
            self::assertNotNull($address);

            return array_keys(array_filter($ids, static fn (string $ip): bool => $ip === $address));
        };
        $client = $this->client();
        $logs = $this->cacheLogs();

        $before = max([0, ...$clients()]);
        self::assertSame(422, $this->placeFrom($client, self::randomAddress()));
        $opened = \count(array_filter($clients(), static fn (int $id): bool => $id > $before));

        self::assertSame([], $logs->getRecords(), 'the lock, the counter and the release worked');
        // The lock, the read and the write of the counter and the release over one connection (none when the connection
        // of an earlier kernel of this process is reused): two before (docs/features/api-runtime/spec.md, D6).
        self::assertLessThanOrEqual(1, $opened, 'one connection for the lock and the counter');
    }

    public function testARouteThatSkipsItsLimitDoesNotConnectToRedis(): void
    {
        // Accepts connections (the backlog of the socket) and never answers: an accepted connection is a connection the
        // API opened.
        $server = @stream_socket_server('tcp://127.0.0.1:6379', $code, $message);
        if (false === $server) {
            self::fail(\sprintf('Port 6379 of the API container is taken: %s.', $message));
        }
        $this->silentRedis = $server;
        $this->redisAt('127.0.0.1');
        $client = $this->client();
        $cart = '/api/v1/guest-carts/0194d2a0-0000-7000-8000-000000000000';

        $client->request('GET', $cart, server: ['REMOTE_ADDR' => '198.51.100.1']);
        $client->request('GET', '/health');

        $unexpected = @stream_socket_accept($server, 0.1);
        self::assertFalse($unexpected, 'the read of a cart without a discount code and the health check do not connect');

        // The same route with the discount code takes its limit: the control that the server sees a connection.
        $client->request('GET', $cart.'?discountCode=ANY', server: ['REMOTE_ADDR' => '198.51.100.1']);
        $connection = @stream_socket_accept($server, 0.1);
        self::assertNotFalse($connection, 'the route with its limit connects');
        fclose($connection);
    }

    /**
     * Places an order through a Redis that goes down between the lock and the counter, on a kernel of its own; returns
     * how long the request took from then on. Null when the lock was not taken within the timeouts of the DSN (the
     * forwarder got no CPU for 50 ms on a loaded host): Redis did not go down while the lock was held.
     */
    private function secondsWithoutTheRedisThatHeldTheLock(): ?float
    {
        self::ensureKernelShutdown();
        // Before the kernel opens any connection: the forwarder inherits the memory of the test.
        $this->forwarder = $forwarder = RedisForwarder::start('127.0.0.1:6379', $this->realRedisHost().':6379');
        $this->redisAt('127.0.0.1');
        $client = $this->client();
        $logs = $this->cacheLogs();
        $down = null;
        InterruptibleStorage::$beforeFetch = static function () use ($forwarder, &$down): void {
            $forwarder->stop(); // after the lock is taken, before the counter is read
            $down = Monotonic::seconds();
        };

        self::assertSame(422, $this->placeFrom($client, self::randomAddress()), 'the request passes, not 500');
        $finished = Monotonic::seconds();

        if (null === $down) {
            self::assertTrue($logs->hasWarningThatContains(self::LOCK_FAILED) || $logs->hasWarningThatContains(self::CONNECTION_FAILED), 'only a failed lock leaves the counter unread');
            InterruptibleStorage::$beforeFetch = null;
            $forwarder->stop();

            return null;
        }
        self::assertFalse($logs->hasWarningThatContains(self::LOCK_FAILED), 'the lock itself was taken');
        self::assertTrue($logs->hasWarningThatContains('Failed to fetch key'), 'the counter fails open');
        self::assertTrue($logs->hasWarningThatContains(self::RELEASE_FAILED), 'the release warns');

        return $finished - $down;
    }

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();

        return $client;
    }

    private function placeFrom(KernelBrowser $client, string $address): int
    {
        $client->request('POST', '/api/v1/orders', server: ['REMOTE_ADDR' => $address, 'CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'redis-limit'], content: '{}');

        return $client->getResponse()->getStatusCode();
    }

    /**
     * An address of its own for every run: the counters outlive the test in Redis.
     */
    private static function randomAddress(): string
    {
        return \sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
    }

    /** The Redis of the stack, also after redisAt(). */
    private function realRedisHost(): string
    {
        $host = $this->redisHost ?? $_SERVER['REDIS_HOST'] ?? $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST');
        self::assertIsString($host);

        return $host;
    }

    private function redisAt(string $host): void
    {
        $this->redisHost ??= $this->realRedisHost();
        $_SERVER['REDIS_HOST'] = $_ENV['REDIS_HOST'] = $host;
        putenv('REDIS_HOST='.$host);
    }

    private function cacheLogs(): TestHandler
    {
        $logger = static::getContainer()->get('monolog.logger.cache');
        self::assertInstanceOf(Logger::class, $logger);
        $handler = new TestHandler(Level::Debug);
        $logger->pushHandler($handler);

        return $handler;
    }
}
