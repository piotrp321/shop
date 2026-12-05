<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The cache in front of the files of the sitemap (Varnish): dropped after a new sitemap is written, so the next
 * request reads the new files instead of waiting for the hour of the cache to pass.
 */
interface SitemapCache
{
    public function invalidate(): void;
}
