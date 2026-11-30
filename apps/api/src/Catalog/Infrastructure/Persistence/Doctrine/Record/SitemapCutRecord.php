<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The published version of the sitemap boundaries for one chunk size: the ids that start the chunks after the first,
 * the number of the products the cut counted and the moment it started. Only defines the schema: DbalSitemapCuts reads
 * and writes the row by DBAL, the write being one INSERT … ON CONFLICT DO UPDATE.
 */
#[ORM\Entity]
#[ORM\Table(name: 'catalog_sitemap_cut')]
class SitemapCutRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::INTEGER)]
        public readonly int $chunkSize,
        /** @var list<string> */
        #[ORM\Column(type: Types::JSONB)]
        public array $boundaries,
        #[ORM\Column(type: Types::BIGINT)]
        public int $productCount,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $cutAt,
    ) {
    }
}
