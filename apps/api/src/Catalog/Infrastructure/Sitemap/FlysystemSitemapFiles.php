<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Sitemap;

use App\Catalog\Application\Port\SitemapFiles;
use League\Flysystem\FilesystemOperator;

/**
 * The files of the sitemap in their own bucket of Garage, which its web endpoint serves to Varnish without a signature
 * (docs/features/seo/spec.md, "Serwowanie"). A file is stored compressed with `Content-Encoding: gzip`, so Varnish keeps
 * and hands out the compressed bytes and unpacks them only for a client that does not take gzip. A PUT of S3 replaces
 * the object whole.
 */
final readonly class FlysystemSitemapFiles implements SitemapFiles
{
    public function __construct(private FilesystemOperator $filesystem)
    {
    }

    public function write(string $path, string $xml): void
    {
        $compressed = gzencode($xml, 6);
        if (false === $compressed) {
            throw new \RuntimeException(\sprintf('The sitemap file %s could not be compressed.', $path));
        }
        $this->filesystem->write($path, $compressed, [
            'ContentType' => 'application/xml; charset=utf-8',
            'ContentEncoding' => 'gzip',
            'CacheControl' => 'public, max-age=300',
        ]);
    }

    public function list(string $prefix): iterable
    {
        foreach ($this->filesystem->listContents($prefix, false) as $item) {
            if ($item->isFile() && null !== $item->lastModified()) {
                yield $item->path() => new \DateTimeImmutable('@'.$item->lastModified());
            }
        }
    }

    public function delete(string $path): void
    {
        $this->filesystem->delete($path);
    }
}
