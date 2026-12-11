<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Port\SitemapProductSource;

/**
 * Products held in memory, returned as the database does it: in the order of `id`, drafts included.
 */
final class FakeSitemapProductSource implements SitemapProductSource
{
    /** @var array<string, array{publicId: int, name: string, published: bool, updatedAt: \DateTimeImmutable}> */
    private array $products = [];

    public function add(string $id, int $publicId, string $name, bool $published = true, string $updatedAt = '2026-11-01T10:00:00+00:00'): void
    {
        $this->products[$id] = ['publicId' => $publicId, 'name' => $name, 'published' => $published, 'updatedAt' => new \DateTimeImmutable($updatedAt)];
        ksort($this->products, \SORT_STRING);
    }

    public function products(): iterable
    {
        foreach ($this->products as $id => $product) {
            yield ['id' => (string) $id] + $product;
        }
    }
}
