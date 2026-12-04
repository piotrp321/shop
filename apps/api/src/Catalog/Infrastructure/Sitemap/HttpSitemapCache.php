<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Sitemap;

use App\Catalog\Application\Port\SitemapCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCache;

final readonly class HttpSitemapCache implements SitemapCache
{
    public function __construct(private StorefrontCache $cache)
    {
    }

    public function invalidate(): void
    {
        $this->cache->purgeSitemap();
    }
}
