<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * StorefrontCache over HTTP: PURGE on the purge listener of Varnish with `xkey-purge` (a hard purge, see
 * infra/varnish/default.vcl) and the `X-Purge-Token` secret, with limits of its own instead of the short defaults of
 * the application's client.
 */
final readonly class HttpStorefrontCache implements StorefrontCache
{
    /** The most tags of one PURGE: the header stays far below the limits of Varnish. */
    private const int MAX_TAGS_PER_REQUEST = 100;

    public function __construct(
        private HttpClientInterface $httpClient,
        #[Autowire(service: 'indexing.bus')] private MessageBusInterface $bus,
        private string $varnishUrl,
        #[\SensitiveParameter] private string $purgeSecret,
        private int $secondPurgeDelayMs,
        private float $timeout = 5.0,
    ) {
    }

    public function invalidateTags(array $tags): void
    {
        $tags = self::checked($tags);
        $this->purgeChecked($tags);
        if (!\in_array(CacheTags::CATALOG, $tags, true) && !\in_array(CacheTags::PAGES, $tags, true)) {
            $this->bus->dispatch(new PurgeStorefrontTags($tags), [new DelayStamp($this->secondPurgeDelayMs)]);
        }
    }

    public function purgeTags(array $tags): void
    {
        $this->purgeChecked(self::checked($tags));
    }

    public function purgeAll(): void
    {
        $this->purge([CacheTags::CATALOG]);
    }

    public function purgePages(): void
    {
        $this->purge([CacheTags::PAGES]);
    }

    public function purgeSitemap(): void
    {
        $this->purge([CacheTags::SITEMAP]);
    }

    /**
     * @param list<string> $tags
     *
     * @return non-empty-list<string> without repetitions
     *
     * @throws \InvalidArgumentException
     */
    private static function checked(array $tags): array
    {
        if ([] === $tags) {
            throw new \InvalidArgumentException('At least one tag must be purged.');
        }
        foreach ($tags as $tag) {
            if (!CacheTags::isTag($tag)) {
                throw new \InvalidArgumentException('A tag to purge must come from CacheTags.');
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * @param non-empty-list<string> $tags
     */
    private function purgeChecked(array $tags): void
    {
        foreach (array_chunk($tags, self::MAX_TAGS_PER_REQUEST) as $part) {
            $this->purge($part);
        }
    }

    /**
     * @param non-empty-list<string> $tags
     *
     * @throws StorefrontCacheFailure
     */
    private function purge(array $tags): void
    {
        try {
            $status = $this->httpClient->request('PURGE', rtrim($this->varnishUrl, '/').'/', [
                'headers' => ['xkey-purge' => implode(' ', $tags), 'X-Purge-Token' => $this->purgeSecret],
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout,
            ])->getStatusCode();
        } catch (ExceptionInterface $e) {
            throw new StorefrontCacheFailure(\sprintf('The Varnish purge failed: %s', $e->getMessage()), previous: $e);
        }
        if (200 !== $status) {
            throw new StorefrontCacheFailure(\sprintf('The Varnish purge failed: HTTP %d.', $status));
        }
    }
}
