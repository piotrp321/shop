<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The files of the sitemap in the object storage, at the paths of their public addresses (`sitemap.xml`,
 * `sitemaps/listing.xml`, `sitemaps/products/<key>.xml`). Writing a file replaces it whole: a reader gets the old file
 * or the new one, never a part.
 */
interface SitemapFiles
{
    public function write(string $path, string $xml): void;

    /**
     * @return iterable<string, \DateTimeImmutable> the path of every file under the prefix and when it was last written
     */
    public function list(string $prefix): iterable;

    public function delete(string $path): void;
}
