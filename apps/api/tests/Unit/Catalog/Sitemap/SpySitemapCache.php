<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Port\SitemapCache;

final class SpySitemapCache implements SitemapCache
{
    public int $invalidations = 0;
    public bool $fail = false;

    public function invalidate(): void
    {
        if ($this->fail) {
            throw new \RuntimeException('Varnish did not answer.');
        }
        ++$this->invalidations;
    }
}
