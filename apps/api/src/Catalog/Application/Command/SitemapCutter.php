<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Port\Clock;
use App\Catalog\Application\Port\SitemapCutLock;
use App\Catalog\Application\Port\SitemapCuts;
use App\Catalog\Application\Port\SitemapProductSource;

/**
 * One cut of the sitemap chunks: under the advisory lock (in a transaction) the boundaries are read by one statement and published as
 * one version (docs/features/admin-queries/spec.md, "Granice mapy strony"). The command `catalog:sitemap:cut` and the
 * handler of the message CutSitemap both run it, so the two never cut at once. The lock, the cut and the write of the version
 * are one transaction (SitemapCutLock): a failure of the cut or of the write leaves the version that was published and the
 * lock released.
 */
final readonly class SitemapCutter
{
    public function __construct(
        private SitemapProductSource $source,
        private SitemapCuts $cuts,
        private SitemapCutLock $lock,
        private Clock $clock,
        private int $chunkSize,
    ) {
    }

    /**
     * @param \DateTimeImmutable|null $requestedAt when the cut was asked for; a version cut at or after it is enough
     *                                             (checked under the lock, so a cut that has just finished answers it)
     */
    public function cut(?\DateTimeImmutable $requestedAt = null): SitemapCutResult
    {
        $result = null;
        $ran = $this->lock->runExclusively(function () use (&$result, $requestedAt): void {
            $result = $this->cutUnderTheLock($requestedAt);
        });

        return $ran && null !== $result ? $result : new SitemapCutResult(SitemapCutStatus::LockHeld);
    }

    private function cutUnderTheLock(?\DateTimeImmutable $requestedAt): SitemapCutResult
    {
        $published = $this->cuts->published($this->chunkSize);
        if (null !== $requestedAt && null !== $published && $published->cutAt >= $requestedAt) {
            return new SitemapCutResult(SitemapCutStatus::AlreadyCut);
        }

        // The time is taken before the cut reads: the data is from that moment or later.
        $cutAt = $this->clock->now();
        $boundaries = $this->source->boundaries($this->chunkSize);
        $this->cuts->publish($this->chunkSize, $boundaries, $cutAt);

        return new SitemapCutResult(SitemapCutStatus::Published, \count($boundaries->ids), $boundaries->productCount);
    }
}
