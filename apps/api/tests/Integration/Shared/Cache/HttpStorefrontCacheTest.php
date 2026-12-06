<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Cache;

use App\Shared\Infrastructure\Http\Cache\HttpStorefrontCache;
use App\Shared\Infrastructure\Http\Cache\PurgeStorefrontTags;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use App\Tests\Support\InMemory\RecordingMessageBus;
use App\Tests\Support\Monotonic;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * HttpStorefrontCache against a real HTTP double for Varnish and the store: the requests, their order, and every
 * failure as an exception.
 */
final class HttpStorefrontCacheTest extends TestCase
{
    private const string PRODUCT = '0192F0C4-7C1A-7C4E-9A6E-3F1D2B4C5A60';
    private const string PURGE_SECRET = 'purge-secret';
    private const string REVALIDATE_SECRET = 'revalidate-secret';

    private ?HttpDouble $double = null;

    protected function tearDown(): void
    {
        $this->double?->stop();
    }

    public function testInvalidatingAProductPurgesItsTagInVarnishThenRevalidatesItInTheStore(): void
    {
        $this->double = HttpDouble::start();

        $this->cache($this->double->url, $this->double->url)->invalidateProduct(self::PRODUCT);

        $requests = $this->double->requests();
        self::assertSame(['varnish', 'store'], array_column($requests, 'side'));
        self::assertSame('PURGE', $requests[0]['method']);
        self::assertSame('/', $requests[0]['path']);
        self::assertSame('product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60', $requests[0]['headers']['xkey-purge']);
        self::assertSame(self::PURGE_SECRET, $requests[0]['headers']['x-purge-token']);
        self::assertSame('POST', $requests[1]['method']);
        self::assertSame('/api/revalidate', $requests[1]['path']);
        self::assertSame('Bearer '.self::REVALIDATE_SECRET, $requests[1]['headers']['authorization']);
        self::assertStringStartsWith('application/json', $requests[1]['headers']['content-type']);
        self::assertSame(['tags' => ['product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60']], json_decode($requests[1]['body'], true));
        self::assertArrayNotHasKey('x-purge-token', $requests[1]['headers']);
        self::assertArrayNotHasKey('authorization', $requests[0]['headers']);
    }

    public function testInvalidatingTagsPurgesAllOfThemInVarnishThenRevalidatesAllOfThemInTheStore(): void
    {
        $this->double = HttpDouble::start();

        $this->cache($this->double->url, $this->double->url)->invalidateTags(['product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60', 'product-slug-buty-puls']);

        $requests = $this->double->requests();
        self::assertSame(['varnish', 'store'], array_column($requests, 'side'));
        self::assertSame('PURGE', $requests[0]['method']);
        self::assertSame('product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60 product-slug-buty-puls', $requests[0]['headers']['xkey-purge']);
        self::assertSame(self::PURGE_SECRET, $requests[0]['headers']['x-purge-token']);
        self::assertSame('/api/revalidate', $requests[1]['path']);
        self::assertSame(['tags' => ['product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60', 'product-slug-buty-puls']], json_decode($requests[1]['body'], true));
    }

    /**
     * The store takes at most 100 tags in one revalidation, so a longer list goes in parts of 100, each purged in
     * Varnish before it is revalidated in the store.
     */
    public function testInvalidatingMoreThanAHundredTagsSendsThemInPartsOfAHundred(): void
    {
        $this->double = HttpDouble::start();
        $tags = array_map(static fn (int $i): string => \sprintf('product-0192f0c4-7c1a-7c4e-9a6e-%012d', $i), range(1, 150));

        $this->cache($this->double->url, $this->double->url)->invalidateTags($tags);

        $requests = $this->double->requests();
        self::assertSame(['varnish', 'store', 'varnish', 'store'], array_column($requests, 'side'));
        self::assertSame(implode(' ', \array_slice($tags, 0, 100)), $requests[0]['headers']['xkey-purge']);
        self::assertSame(['tags' => \array_slice($tags, 0, 100)], json_decode($requests[1]['body'], true));
        self::assertSame(implode(' ', \array_slice($tags, 100)), $requests[2]['headers']['xkey-purge']);
        self::assertSame(['tags' => \array_slice($tags, 100)], json_decode($requests[3]['body'], true));
    }

    /**
     * The second purge is one delayed message with the tags that were purged, revalidated first by its handler.
     */
    public function testInvalidatingTagsSchedulesTheSecondPurgeOfTheSameTags(): void
    {
        $this->double = HttpDouble::start();
        $bus = new RecordingMessageBus();

        (new HttpStorefrontCache(HttpClient::create(), $this->double->url, self::PURGE_SECRET, $this->double->url, self::REVALIDATE_SECRET, bus: $bus, secondPurgeDelayMs: 12000))
            ->invalidateTags(['product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60', 'product-slug-buty-puls']);

        self::assertCount(1, $bus->dispatched);
        $message = $bus->dispatched[0];
        self::assertInstanceOf(PurgeStorefrontTags::class, $message);
        self::assertSame(['product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60', 'product-slug-buty-puls'], $message->tags);
        self::assertTrue($message->revalidate);
        self::assertSame(12000, $bus->envelopes[0]->last(DelayStamp::class)?->getDelay());
    }

    /** A purge of the whole catalog has no second purge: it would empty both caches again. */
    public function testInvalidatingTheCatalogSchedulesNoSecondPurge(): void
    {
        $this->double = HttpDouble::start();
        $bus = new RecordingMessageBus();

        (new HttpStorefrontCache(HttpClient::create(), $this->double->url, self::PURGE_SECRET, $this->double->url, self::REVALIDATE_SECRET, bus: $bus))
            ->invalidateTags(['catalog']);

        self::assertSame([], $bus->dispatched);
    }

    public function testPurgingTagsOnlyPurgesVarnishAndRevalidatesFirstWhenAsked(): void
    {
        $this->double = HttpDouble::start();
        $cache = $this->cache($this->double->url, $this->double->url);

        $cache->purgeTags(['category-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a61']);
        self::assertSame(['varnish'], $this->double->sides());

        $cache->purgeTags(['category-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a61'], true);
        self::assertSame(['varnish', 'store', 'varnish'], $this->double->sides());
        self::assertSame(['tags' => ['category-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a61']], json_decode($this->double->requests()[1]['body'], true));
    }

    public function testAFailedPurgeOfTagsStopsTheRevalidation(): void
    {
        $double = $this->double = HttpDouble::start(['varnish' => ['statuses' => [500]]]);

        $this->assertFailure(fn () => $this->cache($double->url, $double->url)->invalidateTags(['product-slug-buty-puls']), 'Varnish');

        self::assertSame(['varnish'], $double->sides());
    }

    /**
     * Tags come from CacheTags: no tag, or a tag outside its alphabet (a space would purge a second tag, a line break
     * would add a header), is a programming error and sends nothing.
     */
    public function testNoTagOrATagOutsideTheAlphabetOfCacheTagsIsRefusedBeforeAnyRequest(): void
    {
        $double = $this->double = HttpDouble::start();
        $cache = $this->cache($double->url, $double->url);

        foreach ([[], ['catalog other'], ["catalog\r\nX-Evil: 1"], [''], ['Catalog']] as $tags) {
            try {
                $cache->invalidateTags($tags);
                self::fail('Expected InvalidArgumentException.');
            } catch (\InvalidArgumentException) {
            }
        }

        self::assertSame([], $double->sides());
    }

    public function testTheWholeCatalogIsTheCatalogTagInEachLayer(): void
    {
        $this->double = HttpDouble::start();
        $cache = $this->cache($this->double->url, $this->double->url);

        $cache->purgeAll();
        $cache->revalidateAll();

        $requests = $this->double->requests();
        self::assertSame(['varnish', 'store'], array_column($requests, 'side'));
        self::assertSame('catalog', $requests[0]['headers']['xkey-purge']);
        self::assertSame(['tags' => ['catalog']], json_decode($requests[1]['body'], true));
    }

    public function testTheSitemapIsPurgedInVarnishOnlyByItsTag(): void
    {
        $this->double = HttpDouble::start();
        $cache = $this->cache($this->double->url, $this->double->url);

        $cache->purgeSitemap();

        $requests = $this->double->requests();
        self::assertSame(['varnish'], array_column($requests, 'side'));
        self::assertSame('sitemap', $requests[0]['headers']['xkey-purge']);
    }

    public function testAFailedPurgeIsAnExceptionAndStopsTheRevalidation(): void
    {
        $double = $this->double = HttpDouble::start(['varnish' => ['statuses' => [403]]]);

        $this->assertFailure(fn () => $this->cache($double->url, $double->url)->invalidateProduct(self::PRODUCT), 'Varnish');

        self::assertSame(['varnish'], $double->sides());
    }

    public function testAnUnreachableVarnishIsAnExceptionAndStopsTheRevalidation(): void
    {
        $double = $this->double = HttpDouble::start();

        $this->assertFailure(fn () => $this->cache(HttpDouble::refusingUrl(), $double->url)->invalidateProduct(self::PRODUCT), 'Varnish');

        self::assertSame([], $double->sides());
    }

    public function testAFailedRevalidationIsAnException(): void
    {
        $double = $this->double = HttpDouble::start(['store' => ['statuses' => [503]]]);

        $this->assertFailure(fn () => $this->cache($double->url, $double->url)->invalidateProduct(self::PRODUCT), 'store');

        self::assertSame(['varnish', 'store'], $double->sides());
    }

    public function testAnAnswerOtherThan200IsAFailureToo(): void
    {
        $double = $this->double = HttpDouble::start(['store' => ['statuses' => [204]]]);

        $this->assertFailure(fn () => $this->cache($double->url, $double->url)->revalidateAll(), 'store');
    }

    public function testAStoreAnsweringPastItsLimitIsAnException(): void
    {
        $double = $this->double = HttpDouble::start(['store' => ['delay' => 3]]);
        $started = Monotonic::seconds();

        $this->assertFailure(fn () => $this->cache($double->url, $double->url, storeTimeout: 1.0)->invalidateProduct(self::PRODUCT), 'store');

        self::assertLessThan(2.5, Monotonic::seconds() - $started);
    }

    public function testAVarnishAnsweringPastItsLimitIsAnException(): void
    {
        $double = $this->double = HttpDouble::start(['varnish' => ['delay' => 3]]);
        $started = Monotonic::seconds();

        $this->assertFailure(fn () => $this->cache($double->url, $double->url, varnishTimeout: 1.0)->invalidateProduct(self::PRODUCT), 'Varnish');

        self::assertLessThan(2.5, Monotonic::seconds() - $started);
    }

    /**
     * The first request of the route in `next dev` compiles it: a store answering after a few seconds is not a
     * failure with the default limits, although the application's HTTP client stops after 5 s by default. The test
     * scales the client limits down (idle timeout 2 s to 1 s, maximum duration 5 s to 2 s) and the store's answer from
     * 6 s to 3 s: it still answers past both limits of the client, and the default store limit (30 s) still holds
     * the request.
     */
    public function testAStoreAnsweringAfterAFewSecondsFitsTheDefaultLimit(): void
    {
        $this->double = HttpDouble::start(['store' => ['delay' => 3]]);
        $client = HttpClient::create(['timeout' => 1, 'max_duration' => 2]);

        new HttpStorefrontCache($client, $this->double->url, self::PURGE_SECRET, $this->double->url, self::REVALIDATE_SECRET)->invalidateProduct(self::PRODUCT);

        self::assertSame(['varnish', 'store'], $this->double->sides());
    }

    private function cache(string $varnishUrl, string $storeUrl, float $varnishTimeout = 5.0, float $storeTimeout = 30.0): HttpStorefrontCache
    {
        return new HttpStorefrontCache(HttpClient::create(), $varnishUrl, self::PURGE_SECRET, $storeUrl, self::REVALIDATE_SECRET, $varnishTimeout, $storeTimeout);
    }

    private function assertFailure(\Closure $call, string $layer): void
    {
        try {
            $call();
            self::fail('No exception.');
        } catch (StorefrontCacheFailure $failure) {
            self::assertStringContainsString($layer, $failure->getMessage());
            self::assertStringNotContainsString(self::PURGE_SECRET, $failure->getMessage());
            self::assertStringNotContainsString(self::REVALIDATE_SECRET, $failure->getMessage());
        }
    }
}
