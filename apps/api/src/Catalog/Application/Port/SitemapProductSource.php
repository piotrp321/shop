<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Query\SitemapChunkKey;

/**
 * The products of the sitemap, read straight from the Catalog tables by the primary key.
 */
interface SitemapProductSource
{
    /**
     * The ids at positions N + 1, 2N + 1, … of all the products (drafts too) in the order of the id: the starts of
     * the chunks after the first one. No id when there are at most N products. N is the chunk size, lowered to the row
     * limit when it is above it.
     *
     * The cut is one statement, so it reads one state of the data, whatever is inserted or deleted meanwhile, and every
     * chunk of it holds exactly N products of that state (the last one at most N); the count of the products is of the
     * same state. It opens no transaction and does not depend on the isolation level of the caller. It reads the whole
     * key (seconds on millions of products), so it belongs off the request path (SitemapCutter).
     */
    public function boundaries(int $chunkSize): SitemapBoundaries;

    /**
     * The published products of the range of ids, in the order of the id. Reads a bounded number of rows whatever the
     * range is: the products beyond the limit are left out and the read says so (`overflowed`).
     */
    public function publishedInRange(SitemapChunkKey $chunk): SitemapChunkRead;
}
