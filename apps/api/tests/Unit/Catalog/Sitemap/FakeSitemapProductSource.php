<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Port\SitemapBoundaries;
use App\Catalog\Application\Port\SitemapChunkRead;
use App\Catalog\Application\Port\SitemapProductSource;
use App\Catalog\Application\Query\SitemapChunkKey;

final class FakeSitemapProductSource implements SitemapProductSource
{
    /** @var list<int> the chunk sizes the cut was asked for */
    public array $cuts = [];
    /** Runs when the cut is read, before it answers (it may move a clock or fail the way a database does). */
    public ?\Closure $whileCutting = null;

    public function __construct(
        public SitemapBoundaries $boundaries = new SitemapBoundaries([], 0),
        public SitemapChunkRead $range = new SitemapChunkRead([], false),
    ) {
    }

    public function boundaries(int $chunkSize): SitemapBoundaries
    {
        $this->cuts[] = $chunkSize;
        if (null !== $this->whileCutting) {
            ($this->whileCutting)();
        }

        return $this->boundaries;
    }

    public function publishedInRange(SitemapChunkKey $chunk): SitemapChunkRead
    {
        return $this->range;
    }
}
