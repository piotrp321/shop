<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Command\SitemapCutter;
use App\Catalog\Application\Command\SitemapCutStatus;
use App\Catalog\Application\Port\SitemapBoundaries;
use App\Tests\Support\InMemory\FixedCatalogClock;
use PHPUnit\Framework\TestCase;

/**
 * One cut of the sitemap chunks (docs/features/admin-queries/spec.md, "Granice mapy strony"): under the advisory lock it
 * reads the boundaries and publishes them as one version; whatever fails, the version that was published stays.
 */
final class SitemapCutterTest extends TestCase
{
    private const int CHUNK_SIZE = 3;
    private const string ID_4 = '00000000-0000-4000-8000-000000000004';
    private const string ID_7 = '00000000-0000-4000-8000-000000000007';
    private const string OLD_ID = '00000000-0000-4000-8000-000000000001';

    private FakeSitemapProductSource $source;
    private InMemorySitemapCuts $cuts;
    private FakeSitemapCutLock $lock;
    private FixedCatalogClock $clock;

    protected function setUp(): void
    {
        $this->source = new FakeSitemapProductSource(new SitemapBoundaries([self::ID_4, self::ID_7], 8));
        $this->cuts = new InMemorySitemapCuts();
        $this->lock = new FakeSitemapCutLock();
        $this->clock = new FixedCatalogClock(new \DateTimeImmutable('2026-11-28T12:00:00.250000+00:00'));
    }

    public function testItPublishesTheBoundariesWithTheCountOfProductsUnderTheConfiguredChunkSize(): void
    {
        $result = $this->cutter()->cut();

        self::assertSame(SitemapCutStatus::Published, $result->status);
        self::assertSame(2, $result->boundaries);
        self::assertSame(8, $result->products);
        self::assertSame([self::CHUNK_SIZE], $this->source->cuts);
        $version = $this->cuts->versions[self::CHUNK_SIZE];
        self::assertSame([self::ID_4, self::ID_7], $version->boundaries);
        self::assertSame(8, $version->productCount);
        self::assertSame(self::CHUNK_SIZE, $version->chunkSize);
    }

    public function testTheTimeOfTheCutIsTheMomentItStartedNotTheMomentItEnded(): void
    {
        // The data the cut reads is from a moment after the start, so a request made after the version's time has
        // surely been seen by it, and one made before may not have been.
        $this->source->whileCutting = fn () => $this->clock->advance('+12 seconds');

        $this->cutter()->cut();

        self::assertEquals(new \DateTimeImmutable('2026-11-28T12:00:00.250000+00:00'), $this->cuts->versions[self::CHUNK_SIZE]->cutAt);
    }

    public function testTheLockIsHeldWhileItCutsAndReleasedAfterwards(): void
    {
        $heldWhileCutting = null;
        $this->source->whileCutting = function () use (&$heldWhileCutting): void {
            $heldWhileCutting = $this->lock->held;
        };

        $this->cutter()->cut();

        self::assertTrue($heldWhileCutting);
        self::assertFalse($this->lock->held);
        self::assertSame(1, $this->lock->releases);
    }

    public function testWhenAnotherProcessHoldsTheLockNothingIsReadOrPublished(): void
    {
        $this->cuts->seed(self::CHUNK_SIZE, [self::OLD_ID], 4, new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));
        $this->lock->heldByAnother = true;

        $result = $this->cutter()->cut();

        self::assertSame(SitemapCutStatus::LockHeld, $result->status);
        self::assertSame([], $this->source->cuts);
        self::assertSame([self::OLD_ID], $this->cuts->versions[self::CHUNK_SIZE]->boundaries);
        self::assertSame(0, $this->lock->releases, 'The lock of another process is not ours to release.');
    }

    public function testAFailureOfTheCutLeavesThePublishedVersionAndReleasesTheLock(): void
    {
        $this->cuts->seed(self::CHUNK_SIZE, [self::OLD_ID], 4, new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));
        $this->source->whileCutting = static function (): never {
            throw new \RuntimeException('The connection broke.');
        };

        try {
            $this->cutter()->cut();
            self::fail('The failure has to reach the caller.');
        } catch (\RuntimeException $failure) {
            self::assertSame('The connection broke.', $failure->getMessage());
        }

        self::assertSame([self::OLD_ID], $this->cuts->versions[self::CHUNK_SIZE]->boundaries);
        self::assertSame(1, $this->lock->releases);
        self::assertFalse($this->lock->held);
    }

    public function testAFailureOfThePublicationLeavesThePublishedVersionAndReleasesTheLock(): void
    {
        $this->cuts->seed(self::CHUNK_SIZE, [self::OLD_ID], 4, new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));
        $this->cuts->failure = new \RuntimeException('The write failed.');

        try {
            $this->cutter()->cut();
            self::fail('The failure has to reach the caller.');
        } catch (\RuntimeException) {
        }

        self::assertSame([self::OLD_ID], $this->cuts->versions[self::CHUNK_SIZE]->boundaries);
        self::assertFalse($this->lock->held);
    }

    public function testAnEmptyCatalogueIsPublishedAsAVersionWithoutBoundaries(): void
    {
        $this->source->boundaries = new SitemapBoundaries([], 0);

        $result = $this->cutter()->cut();

        self::assertSame(SitemapCutStatus::Published, $result->status);
        self::assertSame([], $this->cuts->versions[self::CHUNK_SIZE]->boundaries);
        self::assertSame(0, $this->cuts->versions[self::CHUNK_SIZE]->productCount);
    }

    public function testARequestMadeBeforeThePublishedVersionWasCutNeedsNoNewCut(): void
    {
        $this->cuts->seed(self::CHUNK_SIZE, [self::OLD_ID], 4, new \DateTimeImmutable('2026-11-28T12:00:00+00:00'));

        $result = $this->cutter()->cut(new \DateTimeImmutable('2026-11-28T11:59:59.900000+00:00'));

        self::assertSame(SitemapCutStatus::AlreadyCut, $result->status);
        self::assertSame([], $this->source->cuts);
        self::assertSame([self::OLD_ID], $this->cuts->versions[self::CHUNK_SIZE]->boundaries);
        self::assertFalse($this->lock->held, 'The lock is released when nothing is cut.');
    }

    public function testARequestMadeAfterThePublishedVersionWasCutIsCutAgain(): void
    {
        $this->cuts->seed(self::CHUNK_SIZE, [self::OLD_ID], 4, new \DateTimeImmutable('2026-11-28T12:00:00+00:00'));

        $result = $this->cutter()->cut(new \DateTimeImmutable('2026-11-28T12:00:00.000001+00:00'));

        self::assertSame(SitemapCutStatus::Published, $result->status);
        self::assertSame([self::ID_4, self::ID_7], $this->cuts->versions[self::CHUNK_SIZE]->boundaries);
    }

    public function testARequestWithoutAnyPublishedVersionIsCut(): void
    {
        $result = $this->cutter()->cut(new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));

        self::assertSame(SitemapCutStatus::Published, $result->status);
    }

    public function testAVersionOfAnotherChunkSizeDoesNotAnswerARequest(): void
    {
        $this->cuts->seed(10, [self::OLD_ID], 4, new \DateTimeImmutable('2026-11-28T12:00:00+00:00'));

        $result = $this->cutter()->cut(new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));

        self::assertSame(SitemapCutStatus::Published, $result->status);
        self::assertSame([self::OLD_ID], $this->cuts->versions[10]->boundaries);
    }

    private function cutter(): SitemapCutter
    {
        return new SitemapCutter($this->source, $this->cuts, $this->lock, $this->clock, self::CHUNK_SIZE);
    }
}
