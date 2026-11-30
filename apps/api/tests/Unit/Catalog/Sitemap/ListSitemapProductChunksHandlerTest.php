<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Query\ListSitemapProductChunks;
use App\Catalog\Application\Query\ListSitemapProductChunksHandler;
use App\Catalog\Application\Query\SitemapChunk;
use App\Catalog\Application\Query\SitemapChunkKey;
use App\Catalog\Application\Query\SitemapChunkList;
use App\Catalog\Application\Query\SitemapCutNotPublished;
use App\Tests\Support\InMemory\FixedCatalogClock;
use PHPUnit\Framework\TestCase;

/**
 * The list of the chunks is the published version and nothing else: it never cuts (docs/features/admin-queries/spec.md,
 * "Granice mapy strony"). Without a version it asks the worker for a cut and answers that it has none yet.
 */
final class ListSitemapProductChunksHandlerTest extends TestCase
{
    private const int CHUNK_SIZE = 3;
    private const string ID_4 = '00000000-0000-4000-8000-000000000004';
    private const string ID_7 = '00000000-0000-4000-8000-000000000007';

    private InMemorySitemapCuts $cuts;
    private RecordingSitemapCutRequests $requests;
    private FixedCatalogClock $clock;

    protected function setUp(): void
    {
        $this->cuts = new InMemorySitemapCuts();
        $this->requests = new RecordingSitemapCutRequests();
        $this->clock = new FixedCatalogClock();
    }

    public function testChunkIRunsFromBoundaryIToBoundaryIPlusOneAndTheEndsAreOpen(): void
    {
        $this->cuts->seed(self::CHUNK_SIZE, [self::ID_4, self::ID_7], 8, new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));

        $ends = array_map(
            static fn (SitemapChunk $chunk): array => [SitemapChunkKey::decode($chunk->key)->from, SitemapChunkKey::decode($chunk->key)->to],
            $this->handle()->chunks,
        );

        self::assertSame([[null, self::ID_4], [self::ID_4, self::ID_7], [self::ID_7, null]], $ends);
        self::assertSame([], $this->requests->requested, 'A published version needs no cut.');
    }

    public function testAVersionWithoutBoundariesIsOneChunkWithBothEndsOpen(): void
    {
        $this->cuts->seed(self::CHUNK_SIZE, [], 2, new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));

        $chunks = $this->handle()->chunks;

        self::assertCount(1, $chunks);
        $key = SitemapChunkKey::decode($chunks[0]->key);
        self::assertNull($key->from);
        self::assertNull($key->to);
    }

    public function testWithoutAVersionItAsksForACutAtTheCurrentTimeAndAnswersThatThereIsNone(): void
    {
        try {
            $this->handle();
            self::fail('Without a version the list is not available.');
        } catch (SitemapCutNotPublished) {
        }

        self::assertEquals([$this->clock->now], $this->requests->requested);
    }

    public function testAVersionOfAnotherChunkSizeIsNotTheVersionOfThisConfiguration(): void
    {
        $this->cuts->seed(10, [self::ID_4], 8, new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));

        try {
            $this->handle();
            self::fail('Only the version of the configured chunk size counts.');
        } catch (SitemapCutNotPublished) {
        }

        self::assertCount(1, $this->requests->requested);
    }

    private function handle(): SitemapChunkList
    {
        return new ListSitemapProductChunksHandler($this->cuts, $this->requests, $this->clock, self::CHUNK_SIZE)(new ListSitemapProductChunks());
    }
}
