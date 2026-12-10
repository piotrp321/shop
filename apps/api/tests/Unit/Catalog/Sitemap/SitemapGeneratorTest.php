<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Sitemap\SitemapChunkKey;
use App\Catalog\Application\Sitemap\SitemapGenerator;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Category\CategoryName;
use App\Catalog\Domain\Category\CategorySlug;
use App\Tests\Support\InMemory\FixedCatalogClock;
use App\Tests\Support\InMemory\InMemoryCategoryRepository;
use PHPUnit\Framework\TestCase;

/**
 * The generation of the sitemap files (docs/features/seo/spec.md, "Generowanie"): chunks of N products by `id`,
 * drafts counted and left out, the listing, the index written last, old files of chunks removed only after they have
 * been out of the index for a while, the cache dropped after a whole run only.
 */
final class SitemapGeneratorTest extends TestCase
{
    private const string STORE = 'https://shop.test';
    private const string HEAD = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
    private const string NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    private FixedCatalogClock $clock;
    private FakeSitemapProductSource $source;
    private InMemorySitemapFiles $files;
    private SpySitemapCache $cache;
    private InMemoryCategoryRepository $categories;

    protected function setUp(): void
    {
        $this->clock = new FixedCatalogClock(new \DateTimeImmutable('2026-12-04T12:00:00+00:00'));
        $this->source = new FakeSitemapProductSource();
        $this->files = new InMemorySitemapFiles($this->clock);
        $this->cache = new SpySitemapCache();
        $this->categories = new InMemoryCategoryRepository();
    }

    public function testChunksHoldNProductsByIdWithDraftsCountedAndLeftOut(): void
    {
        for ($i = 1; $i <= 7; ++$i) {
            $this->source->add(self::id($i), 100 + $i, 'Produkt '.$i, published: 5 !== $i, updatedAt: '2026-11-0'.$i.'T10:00:00+01:00');
        }

        $result = $this->generator()->generate();

        $keys = [
            SitemapChunkKey::between(null, self::id(4))->encode(),
            SitemapChunkKey::between(self::id(4), self::id(7))->encode(),
            SitemapChunkKey::between(self::id(7), null)->encode(),
        ];
        self::assertSame(3, $result->chunks);
        self::assertSame(6, $result->products);
        self::assertSame(
            self::HEAD.'<urlset xmlns="'.self::NS.'">'."\n"
            .'  <url><loc>https://shop.test/p104-produkt-4</loc><lastmod>2026-11-04T10:00:00+01:00</lastmod></url>'."\n"
            .'  <url><loc>https://shop.test/p106-produkt-6</loc><lastmod>2026-11-06T10:00:00+01:00</lastmod></url>'."\n"
            .'</urlset>'."\n",
            $this->files->xml('sitemaps/products/'.$keys[1].'.xml'),
        );
        self::assertStringContainsString('/p107-produkt-7<', $this->files->xml('sitemaps/products/'.$keys[2].'.xml'));
        self::assertSame(
            self::HEAD.'<sitemapindex xmlns="'.self::NS.'">'."\n"
            .'  <sitemap><loc>https://shop.test/sitemaps/listing.xml</loc></sitemap>'."\n"
            .implode('', array_map(static fn (string $key): string => '  <sitemap><loc>https://shop.test/sitemaps/products/'.$key.'.xml</loc></sitemap>'."\n", $keys))
            .'</sitemapindex>'."\n",
            $this->files->xml('sitemap.xml'),
        );
    }

    public function testAnEmptyCatalogHasOneEmptyChunkWithBothEndsOpen(): void
    {
        $result = $this->generator()->generate();

        self::assertSame(1, $result->chunks);
        self::assertSame(
            self::HEAD.'<urlset xmlns="'.self::NS.'">'."\n".'</urlset>'."\n",
            $this->files->xml('sitemaps/products/'.SitemapChunkKey::between(null, null)->encode().'.xml'),
        );
    }

    public function testExactlyNProductsMakeOneChunk(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->source->add(self::id($i), $i, 'Produkt '.$i);
        }

        self::assertSame(1, $this->generator()->generate()->chunks);
    }

    public function testTheListingHasTheHomePageAndEveryCategoryOfTheTreeParentsFirst(): void
    {
        $sport = Category::createRoot(CategoryId::fromString(self::id(1)), CategoryName::of('Sport'), new CategorySlug('sport'));
        $running = Category::createChild(CategoryId::fromString(self::id(2)), CategoryName::of('Bieganie'), new CategorySlug('bieganie'), $sport);
        $home = Category::createRoot(CategoryId::fromString(self::id(3)), CategoryName::of('Dom'), new CategorySlug('dom'), 1);
        foreach ([$sport, $running, $home] as $category) {
            $this->categories->save($category);
        }

        $this->generator()->generate();

        self::assertSame(
            self::HEAD.'<urlset xmlns="'.self::NS.'">'."\n"
            .'  <url><loc>https://shop.test/</loc></url>'."\n"
            .'  <url><loc>https://shop.test/sport</loc></url>'."\n"
            .'  <url><loc>https://shop.test/sport/bieganie</loc></url>'."\n"
            .'  <url><loc>https://shop.test/dom</loc></url>'."\n"
            .'</urlset>'."\n",
            $this->files->xml('sitemaps/listing.xml'),
        );
    }

    public function testTheIndexIsWrittenLastAndTheCacheDroppedAfterIt(): void
    {
        $this->source->add(self::id(1), 1, 'Produkt 1');

        $this->generator()->generate();

        self::assertSame('sitemap.xml', end($this->files->written));
        self::assertSame(1, $this->cache->invalidations);
    }

    public function testAFailedWriteLeavesThePreviousIndexAndTheCache(): void
    {
        foreach ([1, 2, 3, 4] as $i) {
            $this->source->add(self::id($i), $i, 'Produkt '.$i);
        }
        $this->files->put('sitemap.xml', 'previous index', $this->clock->now()->modify('-1 hour'));
        $this->files->failOn = 'sitemaps/products/'.SitemapChunkKey::between(self::id(4), null)->encode().'.xml';

        try {
            $this->generator()->generate();
            self::fail('The failure of the storage must end the run.');
        } catch (\RuntimeException) {
        }

        self::assertSame('previous index', $this->files->xml('sitemap.xml'));
        self::assertSame(0, $this->cache->invalidations);
    }

    public function testAChunkFileOutOfTheIndexIsDeletedOnlyWhenOlderThanTheGrace(): void
    {
        $this->source->add(self::id(1), 1, 'Produkt 1');
        $now = $this->clock->now();
        $this->files->put('sitemaps/products/old.xml', 'x', $now->modify('-3 hours -1 second'));
        $this->files->put('sitemaps/products/recent.xml', 'x', $now->modify('-3 hours'));
        $this->files->put('sitemaps/listing.xml', 'x', $now->modify('-1 day'));

        $result = $this->generator()->generate();

        self::assertSame(1, $result->deleted);
        self::assertArrayNotHasKey('sitemaps/products/old.xml', $this->files->files);
        self::assertArrayHasKey('sitemaps/products/recent.xml', $this->files->files);
        self::assertArrayHasKey('sitemaps/products/'.SitemapChunkKey::between(null, null)->encode().'.xml', $this->files->files);
    }

    public function testAFailedInvalidationEndsTheRunAfterTheFilesAreWritten(): void
    {
        $this->source->add(self::id(1), 1, 'Produkt 1');
        $this->cache->fail = true;

        try {
            $this->generator()->generate();
            self::fail('A failed invalidation must be reported.');
        } catch (\RuntimeException) {
        }

        self::assertStringContainsString('/sitemaps/products/', $this->files->xml('sitemap.xml'));
    }

    public function testTextIsEscapedAndTheSlugIsWorkedOutFromTheName(): void
    {
        $this->source->add(self::id(1), 9, 'Żółta Kurtka');

        (new SitemapGenerator($this->source, $this->files, $this->cache, $this->categories, $this->clock, 'https://shop.test/x?a=1&b=2/', 3))->generate();

        self::assertStringContainsString('<loc>https://shop.test/x?a=1&amp;b=2/p9-zolta-kurtka</loc>', $this->files->xml('sitemaps/products/'.SitemapChunkKey::between(null, null)->encode().'.xml'));
        self::assertStringContainsString('<loc>https://shop.test/x?a=1&amp;b=2/</loc>', $this->files->xml('sitemaps/listing.xml'));
    }

    private function generator(): SitemapGenerator
    {
        return new SitemapGenerator($this->source, $this->files, $this->cache, $this->categories, $this->clock, self::STORE, 3);
    }

    private static function id(int $n): string
    {
        return \sprintf('00000000-0000-4000-8000-%012d', $n);
    }
}
