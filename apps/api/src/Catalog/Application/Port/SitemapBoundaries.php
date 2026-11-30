<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The result of one cut of the sitemap: the starts of the chunks after the first and the number of the products the
 * cut counted, both read from the same state of the data.
 */
final readonly class SitemapBoundaries
{
    /**
     * @param list<string> $ids          lower-case UUIDs in ascending order
     * @param int          $productCount all the products (drafts too) of the state the cut was read from
     */
    public function __construct(
        public array $ids,
        public int $productCount,
    ) {
    }
}
