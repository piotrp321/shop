<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * StorefrontCache over HTTP. Varnish: PURGE with `xkey-purge` (a hard purge, see infra/varnish/default.vcl) and the
 * `X-Purge-Token` secret. The store: POST /api/revalidate with the tags and the bearer secret. Each request has its
 * own limits instead of the short defaults of the application's client: Varnish answers at once, the store may first
 * compile the route (`next dev`).
 *
 * With a bus, every invalidation schedules a second purge of the same tags in Varnish after $secondPurgeDelayMs
 * (PurgeStorefrontTags on the Doctrine transport `scheduled`): Varnish also keeps the HTML of the store pages
 * (docs/features/frontend-cache/spec.md, F6), and a page fetched from the ISR cache between the purge and the
 * revalidation, or being fetched while the purge ran, is stored stale; the second purge comes after the longest such
 * fetch and the age of a listing ISR entry, and revalidates the store first, so an ISR entry written by a render that
 * began before the first revalidation is not fetched again.
 */
final readonly class HttpStorefrontCache implements StorefrontCache
{
    /** The most tags the store takes in one revalidation (MAX_TAGS of apps/store/app/api/revalidate/route.ts). */
    private const int MAX_TAGS_PER_REQUEST = 100;

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $varnishUrl,
        #[\SensitiveParameter] private string $purgeSecret,
        private string $storeUrl,
        #[\SensitiveParameter] private string $revalidateSecret,
        private float $varnishTimeout = 5.0,
        private float $storeTimeout = 30.0,
        private ?MessageBusInterface $bus = null,
        private int $secondPurgeDelayMs = 30000,
    ) {
    }

    public function invalidateProduct(string $productId): void
    {
        $this->invalidateTags([CacheTags::product($productId)]);
    }

    public function invalidateTags(array $tags): void
    {
        if ([] === $tags) {
            throw new \InvalidArgumentException('At least one tag must be invalidated.');
        }
        foreach ($tags as $tag) {
            if (!CacheTags::isTag($tag)) {
                throw new \InvalidArgumentException('A tag to invalidate must come from CacheTags.');
            }
        }

        $tags = array_values(array_unique($tags));
        foreach (array_chunk($tags, self::MAX_TAGS_PER_REQUEST) as $part) {
            $this->purge($part);
            $this->revalidate($part);
        }
        // Not after a purge of the whole catalog (purge-all, a change of the category tree): it would empty both caches a
        // second time, and the race it closes is that of a single page.
        if (!\in_array(CacheTags::CATALOG, $tags, true)) {
            $this->bus?->dispatch(new PurgeStorefrontTags($tags, true), [new DelayStamp($this->secondPurgeDelayMs)]);
        }
    }

    public function purgeTags(array $tags, bool $revalidateFirst = false): void
    {
        if ([] === $tags) {
            throw new \InvalidArgumentException('At least one tag must be purged.');
        }
        foreach ($tags as $tag) {
            if (!CacheTags::isTag($tag)) {
                throw new \InvalidArgumentException('A tag to purge must come from CacheTags.');
            }
        }
        foreach (array_chunk(array_values(array_unique($tags)), self::MAX_TAGS_PER_REQUEST) as $part) {
            if ($revalidateFirst) {
                $this->revalidate($part);
            }
            $this->purge($part);
        }
    }

    public function purgeAll(): void
    {
        $this->purge([CacheTags::CATALOG]);
    }

    public function revalidateAll(): void
    {
        $this->revalidate([CacheTags::CATALOG]);
    }

    public function purgeSitemap(): void
    {
        $this->purge([CacheTags::SITEMAP]);
    }

    /**
     * @param non-empty-list<string> $tags
     */
    private function purge(array $tags): void
    {
        $this->send('Varnish purge', 'PURGE', rtrim($this->varnishUrl, '/').'/', [
            'headers' => ['xkey-purge' => implode(' ', $tags), 'X-Purge-Token' => $this->purgeSecret],
            'timeout' => $this->varnishTimeout,
            'max_duration' => $this->varnishTimeout,
        ]);
    }

    /**
     * @param non-empty-list<string> $tags
     */
    private function revalidate(array $tags): void
    {
        // Variants D and E of docs/features/frontend-cache/spec.md: each replica of the store keeps its own cache, so
        // the revalidation goes to every replica (a comma-separated STORE_INTERNAL_URL) at once, and fails when any fails.
        $responses = [];
        foreach (explode(',', $this->storeUrl) as $url) {
            $responses[] = $this->httpClient->request('POST', rtrim(trim($url), '/').'/api/revalidate', [
                'auth_bearer' => $this->revalidateSecret,
                'json' => ['tags' => $tags],
                'timeout' => $this->storeTimeout,
                'max_duration' => $this->storeTimeout,
            ]);
        }
        foreach ($responses as $response) {
            try {
                $status = $response->getStatusCode();
            } catch (ExceptionInterface $e) {
                throw new StorefrontCacheFailure(\sprintf('The store revalidation failed: %s', $e->getMessage()), previous: $e);
            }
            if (200 !== $status) {
                throw new StorefrontCacheFailure(\sprintf('The store revalidation failed: HTTP %d.', $status));
            }
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws StorefrontCacheFailure
     */
    private function send(string $layer, string $method, string $url, array $options): void
    {
        try {
            $status = $this->httpClient->request($method, $url, $options)->getStatusCode();
        } catch (ExceptionInterface $e) {
            throw new StorefrontCacheFailure(\sprintf('The %s failed: %s', $layer, $e->getMessage()), previous: $e);
        }
        if (200 !== $status) {
            throw new StorefrontCacheFailure(\sprintf('The %s failed: HTTP %d.', $layer, $status));
        }
    }
}
