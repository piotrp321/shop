<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Port\SitemapCutLock;

final class FakeSitemapCutLock implements SitemapCutLock
{
    /** The lock is taken by another process. */
    public bool $heldByAnother = false;
    /** The work runs under the lock. */
    public bool $held = false;
    public int $acquisitions = 0;
    public int $releases = 0;

    public function runExclusively(\Closure $work): bool
    {
        if ($this->heldByAnother) {
            return false;
        }
        $this->held = true;
        ++$this->acquisitions;
        try {
            $work();
        } finally {
            $this->held = false;
            ++$this->releases;
        }

        return true;
    }
}
