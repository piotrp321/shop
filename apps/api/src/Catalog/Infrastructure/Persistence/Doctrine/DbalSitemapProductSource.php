<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\SitemapBoundaries;
use App\Catalog\Application\Port\SitemapChunkRead;
use App\Catalog\Application\Port\SitemapProductSource;
use App\Catalog\Application\Query\SitemapChunkKey;
use App\Catalog\Domain\Product\ProductStatus;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;

/**
 * Reads the sitemap products with DBAL, both statements on the primary key of `catalog_product`: the boundaries are
 * one scan of the key (no table access), a chunk is a range of the key with a limit.
 *
 * The boundaries are cut by one statement (spec docs/features/admin-queries/spec.md, M0): `row_number()` over the whole
 * key, and the count of the products in the same statement. One statement reads one state of the data whatever is
 * inserted or deleted meanwhile (G2), so it needs no transaction of its own and joins the one of the caller without
 * changing its isolation. A chunk holds exactly N products of that state, so it never holds more than the row limit
 * (G1), and no statistics of the table are read. The scan is seconds on millions of products (10 s on 10 million),
 * which is why SitemapCutter runs it off the request path.
 */
final readonly class DbalSitemapProductSource implements SitemapProductSource
{
    public function __construct(
        private Connection $connection,
        private int $rowLimit,
        private LoggerInterface $logger,
    ) {
    }

    public function boundaries(int $chunkSize): SitemapBoundaries
    {
        // A chunk of more than the row limit would be cut short when it is read.
        $step = max(1, min($chunkSize, $this->rowLimit));

        // The rows are the boundaries (the query of M0) and one row without an id that holds the count of the products;
        // the count is a part of the same statement, so it is of the same state as the boundaries.
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, position FROM (SELECT id, row_number() OVER (ORDER BY id) AS position FROM catalog_product) numbered
             WHERE position > 1 AND (position - 1) % :size = 0
             UNION ALL
             SELECT NULL, count(*) FROM catalog_product
             ORDER BY position',
            ['size' => $step],
            ['size' => ParameterType::INTEGER],
        );

        $ids = [];
        $productCount = 0;
        foreach ($rows as $row) {
            if (null === $row['id']) {
                \assert(\is_int($row['position']));
                $productCount = $row['position'];

                continue;
            }
            \assert(\is_string($row['id']));
            $ids[] = strtolower($row['id']);
        }

        return new SitemapBoundaries($ids, $productCount);
    }

    public function publishedInRange(SitemapChunkKey $chunk): SitemapChunkRead
    {
        $conditions = [];
        $params = ['limit' => $this->rowLimit + 1];
        if (null !== $chunk->from) {
            $conditions[] = 'id >= CAST(:from AS uuid)';
            $params['from'] = $chunk->from;
        }
        if (null !== $chunk->to) {
            $conditions[] = 'id < CAST(:to AS uuid)';
            $params['to'] = $chunk->to;
        }

        // The limit applies to the range before the status is looked at, so drafts count and the read stays bounded.
        $rows = $this->connection->fetchAllAssociative(
            'SELECT slug, status, updated_at FROM catalog_product'
            .([] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions))
            .' ORDER BY id LIMIT :limit',
            $params,
            ['limit' => ParameterType::INTEGER],
        );
        $overflowed = \count($rows) > $this->rowLimit;
        if ($overflowed) {
            $this->logger->warning('A sitemap chunk has more than the row limit of products; the products beyond it are left out until the chunks are cut again.', ['limit' => $this->rowLimit]);
            $rows = \array_slice($rows, 0, $this->rowLimit);
        }

        $products = [];
        foreach ($rows as $row) {
            \assert(\is_string($row['slug']) && \is_string($row['status']) && \is_string($row['updated_at']));
            if (ProductStatus::Published->value === $row['status']) {
                $products[] = ['slug' => $row['slug'], 'updatedAt' => new \DateTimeImmutable($row['updated_at'])];
            }
        }

        return new SitemapChunkRead($products, $overflowed);
    }
}
