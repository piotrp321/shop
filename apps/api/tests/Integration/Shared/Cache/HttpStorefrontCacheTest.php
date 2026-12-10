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
 * HttpStorefrontCache against a real HTTP double for Varnish: the PURGE requests, the second purge of a change
 * (docs/features/frontend-cache/spec.md, F11) and every failure as an exception.
 */
final class HttpStorefrontCacheTest extends TestCase
{
    private const string PURGE_SECRET = 'purge-secret';
    private const int SECOND_PURGE_DELAY_MS = 30_000;

    private ?HttpDouble $double = null;
    private RecordingMessageBus $bus;

    protected function setUp(): void
    {
        $this->bus = new RecordingMessageBus();
    }

    protected function tearDown(): void
    {
        $this->double?->stop();
    }

    public function testInvalidatingTagsPurgesThemOnceNowAndSchedulesTheSecondPurge(): void
    {
        $this->double = HttpDouble::start();
        $tags = ['product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60', 'product-slug-buty-puls', 'product-slug-buty-puls'];

        $this->cache($this->double->url)->invalidateTags($tags);

        $requests = $this->double->requests();
        self::assertSame(['PURGE'], array_column($requests, 'method'));
        self::assertSame('/', $requests[0]['path']);
        self::assertSame('product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60 product-slug-buty-puls', $requests[0]['headers']['xkey-purge']);
        self::assertSame(self::PURGE_SECRET, $requests[0]['headers']['x-purge-token']);
        self::assertEquals([new PurgeStorefrontTags(['product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60', 'product-slug-buty-puls'])], $this->bus->dispatched);
        self::assertSame(self::SECOND_PURGE_DELAY_MS, $this->bus->envelopes[0]->last(DelayStamp::class)?->getDelay());
    }

    /**
     * The whole catalog and all the pages are purged by the operator or a deployment: no second purge, which would
     * empty the whole cache again.
     */
    public function testTheCatalogAndThePagesHaveNoSecondPurge(): void
    {
        $this->double = HttpDouble::start();
        $cache = $this->cache($this->double->url);

        $cache->invalidateTags(['catalog']);
        $cache->purgeAll();
        $cache->purgePages();
        $cache->purgeSitemap();
        $cache->purgeTags(['product-slug-buty-puls']);

        self::assertSame(['catalog', 'catalog', 'pages', 'sitemap', 'product-slug-buty-puls'], array_column(array_column($this->double->requests(), 'headers'), 'xkey-purge'));
        self::assertSame([], $this->bus->dispatched);
    }

    public function testTagsArePurgedInPartsWhoseHeaderStaysBelowTheLimitOfVarnish(): void
    {
        $this->double = HttpDouble::start();
        // 150 product tags and 30 slugs of the longest length: about 13 KB, over the 8 KB of one header in Varnish.
        $tags = [
            ...array_map(static fn (int $i): string => \sprintf('product-0192f0c4-7c1a-7c4e-9a6e-%012d', $i), range(1, 150)),
            ...array_map(static fn (int $i): string => 'product-slug-'.str_repeat('a', 197).\sprintf('%03d', $i), range(1, 30)),
        ];

        $this->cache($this->double->url)->invalidateTags($tags);

        $headers = array_column(array_column($this->double->requests(), 'headers'), 'xkey-purge');
        self::assertGreaterThan(1, \count($headers));
        foreach ($headers as $header) {
            self::assertLessThanOrEqual(4096, \strlen($header));
        }
        self::assertSame($tags, explode(' ', implode(' ', $headers)));
        self::assertEquals([new PurgeStorefrontTags($tags)], $this->bus->dispatched);
    }

    /**
     * Tags come from CacheTags: no tag, or a tag outside its alphabet (a space would purge a second tag, a line break
     * would add a header), is a programming error and sends nothing.
     */
    public function testNoTagOrATagOutsideTheAlphabetOfCacheTagsIsRefusedBeforeAnyRequest(): void
    {
        $double = $this->double = HttpDouble::start();
        $cache = $this->cache($double->url);

        foreach ([[], ['catalog other'], ["catalog\r\nX-Evil: 1"], [''], ['Catalog'], ['listing-a//b']] as $tags) {
            foreach ([$cache->invalidateTags(...), $cache->purgeTags(...)] as $call) {
                try {
                    $call($tags);
                    self::fail('Expected InvalidArgumentException.');
                } catch (\InvalidArgumentException) {
                }
            }
        }

        self::assertSame([], $double->requests());
        self::assertSame([], $this->bus->dispatched);
    }

    public function testAFailedPurgeIsAnExceptionAndSchedulesNothing(): void
    {
        $double = $this->double = HttpDouble::start(['statuses' => [403]]);

        $this->assertFailure(fn () => $this->cache($double->url)->invalidateTags(['product-slug-buty-puls']));

        self::assertCount(1, $double->requests());
        self::assertSame([], $this->bus->dispatched);
    }

    public function testAnUnreachableVarnishIsAnException(): void
    {
        $this->assertFailure(fn () => $this->cache(HttpDouble::refusingUrl())->purgeAll());
    }

    public function testAVarnishAnsweringPastItsLimitIsAnException(): void
    {
        $double = $this->double = HttpDouble::start(['delay' => 3]);
        $started = Monotonic::seconds();

        $this->assertFailure(fn () => $this->cache($double->url, 1.0)->purgePages());

        self::assertLessThan(2.5, Monotonic::seconds() - $started);
    }

    private function cache(string $varnishUrl, float $timeout = 5.0): HttpStorefrontCache
    {
        return new HttpStorefrontCache(HttpClient::create(), $this->bus, $varnishUrl, self::PURGE_SECRET, self::SECOND_PURGE_DELAY_MS, $timeout);
    }

    private function assertFailure(\Closure $call): void
    {
        try {
            $call();
            self::fail('No exception.');
        } catch (StorefrontCacheFailure $failure) {
            self::assertStringContainsString('Varnish', $failure->getMessage());
            self::assertStringNotContainsString(self::PURGE_SECRET, $failure->getMessage());
        }
    }
}
