<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\PublishedSitemapCut;
use App\Catalog\Application\Port\SitemapBoundaries;
use App\Catalog\Application\Port\SitemapCuts;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The published versions of the sitemap boundaries by DBAL (the record only defines the schema): one row per chunk
 * size, replaced by one INSERT … ON CONFLICT DO UPDATE. A statement is atomic, so a reader sees the row before or after
 * it, never a part, and a statement that fails (the boundaries of the new version cannot be stored, the connection is
 * lost) leaves the row as it was, with no transaction of its own.
 */
final readonly class DbalSitemapCuts implements SitemapCuts
{
    public function __construct(private Connection $connection)
    {
    }

    public function published(int $chunkSize): ?PublishedSitemapCut
    {
        $row = $this->connection->fetchAssociative(
            'SELECT boundaries, product_count, cut_at FROM catalog_sitemap_cut WHERE chunk_size = :size',
            ['size' => $chunkSize],
            ['size' => ParameterType::INTEGER],
        );
        if (false === $row) {
            return null;
        }
        \assert(\is_string($row['boundaries']) && \is_int($row['product_count']) && \is_string($row['cut_at']));
        /** @var list<string> $boundaries */
        $boundaries = json_decode($row['boundaries'], true, flags: \JSON_THROW_ON_ERROR);

        return new PublishedSitemapCut($chunkSize, $boundaries, $row['product_count'], new \DateTimeImmutable($row['cut_at']));
    }

    public function publish(int $chunkSize, SitemapBoundaries $boundaries, \DateTimeImmutable $cutAt): void
    {
        $this->connection->executeStatement(
            'INSERT INTO catalog_sitemap_cut (chunk_size, boundaries, product_count, cut_at)
             VALUES (:size, CAST(:boundaries AS jsonb), :products, CAST(:cutAt AS timestamptz))
             ON CONFLICT (chunk_size) DO UPDATE
             SET boundaries = EXCLUDED.boundaries, product_count = EXCLUDED.product_count, cut_at = EXCLUDED.cut_at',
            [
                'size' => $chunkSize,
                'boundaries' => json_encode($boundaries->ids, \JSON_THROW_ON_ERROR),
                'products' => $boundaries->productCount,
                // To the second, rounded down (the column is TIMESTAMP(0)): a version never looks newer than its cut.
                'cutAt' => $cutAt->format('Y-m-d H:i:sP'),
            ],
            ['size' => ParameterType::INTEGER, 'products' => ParameterType::INTEGER],
        );
    }
}
