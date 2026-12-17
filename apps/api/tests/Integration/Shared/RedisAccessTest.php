<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Infrastructure\Http\RateLimitRedis;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The API is the user `api` of the Redis of the stack (infra/docker-compose.yml, redis; the chart defines the same
 * user): it reads and writes only the keys under its prefix, so the password of the API opens no session of the store,
 * and it runs no administrative or dangerous command.
 */
final class RedisAccessTest extends KernelTestCase
{
    public function testTheApiReachesOnlyTheKeysUnderItsPrefixAndRunsNoDangerousCommand(): void
    {
        $api = self::getContainer()->get('rate_limiter.redis_connection');
        self::assertInstanceOf(\Redis::class, $api);
        $operator = new \Redis();
        $operator->connect((string) getenv('REDIS_HOST'), 6379, 1.0);
        $operator->auth((string) getenv('REDIS_PASSWORD'));
        $key = 'redis-access-test:'.bin2hex(random_bytes(8));
        $session = 'session:'.$key;
        $operator->set($session, 'tokens', ['EX' => 60]);

        try {
            self::assertTrue($api->set($key, 'own', ['EX' => 60]));
            self::assertSame('own', $operator->get(RateLimitRedis::KEY_PREFIX.$key), 'the connection writes under the prefix of the API');

            // Raw commands: the connection adds no prefix to their keys.
            foreach ([['GET', $session], ['SET', $session, 'forged'], ['DEL', $session], ['KEYS', '*'], ['CONFIG', 'GET', 'requirepass'], ['ACL', 'LIST']] as $command) {
                try {
                    $api->rawCommand(...$command);
                    self::fail(implode(' ', $command).' was not refused');
                } catch (\RedisException $refused) {
                    self::assertStringStartsWith('NOPERM', $refused->getMessage(), implode(' ', $command));
                }
            }
            self::assertSame('tokens', $operator->get($session));
        } finally {
            $operator->del($session, RateLimitRedis::KEY_PREFIX.$key);
        }
    }
}
