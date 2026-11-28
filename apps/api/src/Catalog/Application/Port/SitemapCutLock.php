<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * One cut of the sitemap at a time, across processes (the command, the worker). Released when the holder dies.
 */
interface SitemapCutLock
{
    /**
     * @return bool false when another process holds the lock
     */
    public function tryAcquire(): bool;

    public function release(): void;
}
