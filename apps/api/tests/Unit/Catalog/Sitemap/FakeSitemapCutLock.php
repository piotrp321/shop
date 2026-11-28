<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Port\SitemapCutLock;

final class FakeSitemapCutLock implements SitemapCutLock
{
    /** The lock is taken by another process. */
    public bool $heldByAnother = false;
    public bool $held = false;
    public int $acquisitions = 0;
    public int $releases = 0;

    public function tryAcquire(): bool
    {
        if ($this->heldByAnother) {
            return false;
        }
        $this->held = true;
        ++$this->acquisitions;

        return true;
    }

    public function release(): void
    {
        $this->held = false;
        ++$this->releases;
    }
}
