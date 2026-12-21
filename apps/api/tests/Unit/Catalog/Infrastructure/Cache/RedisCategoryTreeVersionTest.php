<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure\Cache;

use App\Catalog\Infrastructure\Cache\RedisCategoryTreeVersion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Cache\CacheInterface;

final class RedisCategoryTreeVersionTest extends TestCase
{
    public function testBumpChangesTheVersion(): void
    {
        $pool = new ArrayAdapter();
        $version = new RedisCategoryTreeVersion(static fn (): CacheInterface => $pool);
        $first = $version->current();

        self::assertSame($first, $version->current());
        $version->bump();
        self::assertNotSame($first, $version->current());
    }

    public function testADeleteThatReturnsFalseIsAFailureSoTheInvalidationIsRetried(): void
    {
        $pool = $this->createStub(CacheInterface::class);
        $pool->method('delete')->willReturn(false);
        $version = new RedisCategoryTreeVersion(static fn (): CacheInterface => $pool);

        $this->expectException(\RuntimeException::class);
        $version->bump();
    }
}
