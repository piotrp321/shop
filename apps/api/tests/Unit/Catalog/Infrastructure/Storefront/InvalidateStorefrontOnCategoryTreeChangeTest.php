<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure\Storefront;

use App\Catalog\Application\Event\CategoryTreeChanged;
use App\Catalog\Application\Event\CategoryTreeChangeKind;
use App\Catalog\Infrastructure\Storefront\InvalidateStorefrontOnCategoryTreeChange;
use App\Tests\Support\InMemory\InMemoryCategoryTreeVersion;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use PHPUnit\Framework\TestCase;

final class InvalidateStorefrontOnCategoryTreeChangeTest extends TestCase
{
    public function testTheCopiesOfTheTreeAreMadeStaleAndTheCatalogIsPurged(): void
    {
        $version = new InMemoryCategoryTreeVersion();
        $cache = new SpyStorefrontCache();
        $before = $version->current();

        $this->handle($version, $cache);

        self::assertNotSame($before, $version->current());
        self::assertSame(['tags:catalog'], $cache->calls);
    }

    public function testAFailedBumpThrowsSoMessengerRetriesAndTheRetryMakesTheCopiesStale(): void
    {
        $version = new InMemoryCategoryTreeVersion();
        $version->failNextBump = true;
        $cache = new SpyStorefrontCache();
        $before = $version->current();

        try {
            $this->handle($version, $cache);
            self::fail('The failed bump must reach Messenger.');
        } catch (\RuntimeException) {
        }
        self::assertSame($before, $version->current(), 'the copies are still valid until the retry');
        self::assertSame(['tags:catalog'], $cache->calls, 'the purge does not wait for the version');

        $this->handle($version, $cache);

        self::assertNotSame($before, $version->current());
    }

    private function handle(InMemoryCategoryTreeVersion $version, SpyStorefrontCache $cache): void
    {
        (new InvalidateStorefrontOnCategoryTreeChange($cache, $version))(
            new CategoryTreeChanged('00000000-0000-4000-8000-000000000001', CategoryTreeChangeKind::cases()[0], new \DateTimeImmutable()),
        );
    }
}
