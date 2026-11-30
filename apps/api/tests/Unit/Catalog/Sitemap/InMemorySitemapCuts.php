<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Port\PublishedSitemapCut;
use App\Catalog\Application\Port\SitemapBoundaries;
use App\Catalog\Application\Port\SitemapCuts;

final class InMemorySitemapCuts implements SitemapCuts
{
    /** @var array<int, PublishedSitemapCut> the published version by chunk size */
    public array $versions = [];
    /** Thrown by the next `publish` (the version stays as it was). */
    public ?\Throwable $failure = null;
    public int $reads = 0;

    public function published(int $chunkSize): ?PublishedSitemapCut
    {
        ++$this->reads;

        return $this->versions[$chunkSize] ?? null;
    }

    public function publish(int $chunkSize, SitemapBoundaries $boundaries, \DateTimeImmutable $cutAt): void
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }
        $this->versions[$chunkSize] = new PublishedSitemapCut($chunkSize, $boundaries->ids, $boundaries->productCount, $cutAt);
    }

    /**
     * @param list<string> $boundaries
     */
    public function seed(int $chunkSize, array $boundaries, int $productCount, \DateTimeImmutable $cutAt): void
    {
        $this->versions[$chunkSize] = new PublishedSitemapCut($chunkSize, $boundaries, $productCount, $cutAt);
    }
}
