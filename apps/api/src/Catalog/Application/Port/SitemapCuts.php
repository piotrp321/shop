<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The published versions of the sitemap boundaries, one per chunk size. The endpoints of the sitemap read the
 * version; they never cut.
 */
interface SitemapCuts
{
    /**
     * @return PublishedSitemapCut|null null while no cut was published for the chunk size
     */
    public function published(int $chunkSize): ?PublishedSitemapCut;

    /**
     * Replaces the version of the chunk size by a new one in one write: a reader sees the version before or the whole
     * version after, never a part, and a write that fails leaves the version before.
     */
    public function publish(int $chunkSize, SitemapBoundaries $boundaries, \DateTimeImmutable $cutAt): void;
}
