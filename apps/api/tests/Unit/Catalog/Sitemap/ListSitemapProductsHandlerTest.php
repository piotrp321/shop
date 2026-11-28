<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Port\SitemapChunkRead;
use App\Catalog\Application\Query\ListSitemapProducts;
use App\Catalog\Application\Query\ListSitemapProductsHandler;
use App\Catalog\Application\Query\SitemapChunkKey;
use App\Catalog\Application\Query\SitemapProductList;
use App\Tests\Support\InMemory\FixedCatalogClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * G3 (docs/features/admin-queries/spec.md): a chunk of the published version that has outgrown the row limit since
 * the cut is cut short and asks the worker for a new cut; a key made by hand or issued by an older cut never does.
 */
final class ListSitemapProductsHandlerTest extends TestCase
{
    private const int CHUNK_SIZE = 3;
    private const string ID_4 = '00000000-0000-4000-8000-000000000004';
    private const string ID_7 = '00000000-0000-4000-8000-000000000007';
    private const string ID_9 = '00000000-0000-4000-8000-000000000009';

    private FakeSitemapProductSource $source;
    private InMemorySitemapCuts $cuts;
    private RecordingSitemapCutRequests $requests;
    private FixedCatalogClock $clock;

    protected function setUp(): void
    {
        $this->source = new FakeSitemapProductSource(range: new SitemapChunkRead([['slug' => 'a', 'updatedAt' => new \DateTimeImmutable('2026-01-01T00:00:00+00:00')]], true));
        $this->cuts = new InMemorySitemapCuts();
        $this->cuts->seed(self::CHUNK_SIZE, [self::ID_4, self::ID_7], 8, new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));
        $this->requests = new RecordingSitemapCutRequests();
        $this->clock = new FixedCatalogClock();
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function chunksOfThePublishedVersion(): iterable
    {
        yield 'the first, without a start' => [null, self::ID_4];
        yield 'one in the middle' => [self::ID_4, self::ID_7];
        yield 'the last, without an end' => [self::ID_7, null];
    }

    #[DataProvider('chunksOfThePublishedVersion')]
    public function testAChunkOfThePublishedVersionOverTheRowLimitAsksForANewCutAndIsStillAnswered(?string $from, ?string $to): void
    {
        $list = $this->handle($from, $to);

        self::assertCount(1, $list->items, 'The products within the limit are still answered.');
        self::assertEquals([$this->clock->now], $this->requests->requested);
    }

    public function testTheOnlyChunkOfAVersionWithoutBoundariesIsAChunkOfIt(): void
    {
        $this->cuts->seed(self::CHUNK_SIZE, [], 2, new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));

        $this->handle(null, null);

        self::assertCount(1, $this->requests->requested);
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function chunksThatAreNotOfThePublishedVersion(): iterable
    {
        yield 'the whole range, made by hand' => [null, null];
        yield 'two chunks together' => [self::ID_4, null];
        yield 'a chunk of an older cut' => [self::ID_4, self::ID_9];
        yield 'a start that is no boundary' => [self::ID_9, null];
    }

    #[DataProvider('chunksThatAreNotOfThePublishedVersion')]
    public function testAKeyThatIsNotAChunkOfThePublishedVersionNeverAsksForACut(?string $from, ?string $to): void
    {
        $list = $this->handle($from, $to);

        self::assertCount(1, $list->items);
        self::assertSame([], $this->requests->requested);
    }

    public function testAChunkWithinTheRowLimitAsksForNothingAndDoesNotReadTheVersion(): void
    {
        $this->source->range = new SitemapChunkRead([], false);

        $this->handle(self::ID_4, self::ID_7);

        self::assertSame([], $this->requests->requested);
        self::assertSame(0, $this->cuts->reads);
    }

    public function testWithoutAPublishedVersionNoKeyIsOneOfIt(): void
    {
        $this->cuts->versions = [];

        $this->handle(null, null);

        self::assertSame([], $this->requests->requested);
    }

    private function handle(?string $from, ?string $to): SitemapProductList
    {
        $handler = new ListSitemapProductsHandler($this->source, $this->cuts, $this->requests, $this->clock, self::CHUNK_SIZE);

        return $handler(new ListSitemapProducts(SitemapChunkKey::between($from, $to)->encode()));
    }
}
