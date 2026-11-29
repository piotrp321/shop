<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The version of the sitemap boundaries that the endpoints read: the cut for one chunk size, as it was published.
 */
final readonly class PublishedSitemapCut
{
    /**
     * @param list<string>       $boundaries lower-case UUIDs in ascending order: the starts of the chunks after the first
     * @param \DateTimeImmutable $cutAt      the moment the cut started; the data it read is from that moment or later
     */
    public function __construct(
        public int $chunkSize,
        public array $boundaries,
        public int $productCount,
        public \DateTimeImmutable $cutAt,
    ) {
    }
}
