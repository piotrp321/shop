<?php

declare(strict_types=1);

namespace App\Catalog\Application\Sitemap;

use App\Catalog\Application\Address\ProductSlug;
use App\Catalog\Application\Port\Clock;
use App\Catalog\Application\Port\SitemapCache;
use App\Catalog\Application\Port\SitemapFiles;
use App\Catalog\Application\Port\SitemapProductSource;
use App\Catalog\Application\Query\CategoryNode;
use App\Catalog\Application\Query\CategoryTreeBuilder;
use App\Catalog\Domain\Category\CategoryRepository;

/**
 * Writes the whole sitemap as files of the object storage (docs/features/seo/spec.md, "Generowanie"): the listing,
 * one file per chunk of N products in the order of `id` (one streamed pass over the products, a chunk in memory), then
 * the index, last. Every file is replaced whole, so until the index is written the old index stays and every chunk it
 * names is still there: a run that fails half way leaves a sitemap that works. Files of chunks that are no longer in
 * the index (the bounds moved) are deleted once they have not been written for GRACE, so an index read by a crawler
 * shortly before still finds its chunks; the age alone also keeps a second run at the same time from deleting what the
 * other one has just written. The cache in front of the files is dropped after the index only.
 */
final readonly class SitemapGenerator
{
    public const string INDEX = 'sitemap.xml';
    public const string LISTING = 'sitemaps/listing.xml';
    public const string CHUNKS = 'sitemaps/products/';
    private const string GRACE = '-3 hours';

    private string $storeUrl;

    public function __construct(
        private SitemapProductSource $source,
        private SitemapFiles $files,
        private SitemapCache $cache,
        private CategoryRepository $categories,
        private Clock $clock,
        string $storeUrl,
        private int $chunkSize,
    ) {
        $this->storeUrl = rtrim($storeUrl, '/');
    }

    public function generate(): SitemapGenerationResult
    {
        $startedAt = $this->clock->now();

        $this->files->write(self::LISTING, SitemapXml::urlSet($this->listing()));

        $locations = [$this->storeUrl.'/'.self::LISTING];
        $written = [];
        $products = 0;
        $from = null;
        $chunk = [];
        foreach ($this->source->products() as $product) {
            if (\count($chunk) === $this->chunkSize) {
                $path = $this->writeChunk($from, $product['id'], $chunk);
                $written[$path] = true;
                $locations[] = $this->storeUrl.'/'.$path;
                $from = $product['id'];
                $chunk = [];
            }
            $chunk[] = $product;
            $products += $product['published'] ? 1 : 0;
        }
        $path = $this->writeChunk($from, null, $chunk);
        $written[$path] = true;
        $locations[] = $this->storeUrl.'/'.$path;

        $this->files->write(self::INDEX, SitemapXml::index($locations));

        $deleted = 0;
        $staleBefore = $startedAt->modify(self::GRACE);
        foreach ($this->files->list(self::CHUNKS) as $path => $writtenAt) {
            if (!isset($written[$path]) && $writtenAt < $staleBefore) {
                $this->files->delete($path);
                ++$deleted;
            }
        }

        $this->cache->invalidate();

        return new SitemapGenerationResult(\count($written), $products, $deleted);
    }

    /**
     * The file of the chunk from `$from` (inclusive) to `$to` (exclusive; null: open end) with its published products,
     * each at the address of its page `/p<publicId>-<slug>` (docs/features/storefront-urls/spec.md).
     *
     * @param list<array{id: string, publicId: int, name: string, published: bool, updatedAt: \DateTimeImmutable}> $chunk
     */
    private function writeChunk(?string $from, ?string $to, array $chunk): string
    {
        $path = self::CHUNKS.SitemapChunkKey::between($from, $to)->encode().'.xml';
        $entries = [];
        foreach ($chunk as $product) {
            if ($product['published']) {
                $entries[] = ['loc' => $this->storeUrl.'/p'.$product['publicId'].'-'.ProductSlug::of($product['name']), 'lastmod' => $product['updatedAt']];
            }
        }
        $this->files->write($path, SitemapXml::urlSet($entries));

        return $path;
    }

    /**
     * @return \Generator<array{loc: string}>
     */
    private function listing(): \Generator
    {
        yield ['loc' => $this->storeUrl.'/'];
        yield from $this->categoryEntries(CategoryTreeBuilder::build($this->categories->all()));
    }

    /**
     * @param list<CategoryNode> $nodes
     *
     * @return \Generator<array{loc: string}>
     */
    private function categoryEntries(array $nodes): \Generator
    {
        foreach ($nodes as $node) {
            yield ['loc' => $this->storeUrl.'/'.implode('/', array_map(rawurlencode(...), explode('/', $node->path)))];
            yield from $this->categoryEntries($node->children);
        }
    }
}
