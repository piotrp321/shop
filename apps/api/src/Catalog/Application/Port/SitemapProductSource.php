<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The products of the sitemap, read straight from the Catalog tables.
 */
interface SitemapProductSource
{
    /**
     * Every product of every status in the order of `id` (lower case), streamed: drafts and withdrawn products count
     * towards the chunks, so the bounds of a chunk do not move when a product is published or withdrawn.
     *
     * @return iterable<array{id: string, publicId: int, name: string, published: bool, updatedAt: \DateTimeImmutable}>
     */
    public function products(): iterable;
}
