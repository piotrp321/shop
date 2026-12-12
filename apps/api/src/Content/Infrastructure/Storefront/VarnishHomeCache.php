<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Storefront;

use App\Content\Application\Port\HomeStorefrontCache;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\StorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use Psr\Log\LoggerInterface;

/**
 * The tag `home` of Varnish (docs/features/content/spec.md): the home page of the store. The first purge is sent now
 * and a second one a few seconds later (StorefrontCache::invalidateTags). Called after the write is committed, so a
 * failure of Varnish does not undo the write: it is logged, and the page ends with the TTL of 30 s of the home page.
 */
final readonly class VarnishHomeCache implements HomeStorefrontCache
{
    public function __construct(private StorefrontCache $cache, private LoggerInterface $logger)
    {
    }

    public function homeChanged(): void
    {
        try {
            $this->cache->invalidateTags([CacheTags::HOME]);
        } catch (StorefrontCacheFailure $e) {
            $this->logger->warning('The purge of the home page of the store failed.', ['exception' => $e]);
        }
    }
}
