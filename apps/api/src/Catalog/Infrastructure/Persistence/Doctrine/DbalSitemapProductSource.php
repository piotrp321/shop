<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\SitemapProductSource;
use App\Catalog\Domain\Product\ProductStatus;
use Doctrine\DBAL\Connection;

/**
 * Streams the products of the sitemap with one query through a cursor of PostgreSQL, fetched in batches. One pass in
 * the order of the primary key is a sequential scan and a sort: reading the heap in the order of random UUIDs (a range
 * of the key per chunk) costs a random page read per row, about 150 times longer at 10 million products
 * (docs/features/seo/spec.md, "Pomiar"). The cursor needs a transaction, which holds one snapshot for the run;
 * `cursor_tuple_fraction = 1` keeps the planner from choosing the index for the first rows. The transaction only reads
 * and is rolled back, also when the caller stops early.
 */
final readonly class DbalSitemapProductSource implements SitemapProductSource
{
    private const int BATCH = 10_000;

    public function __construct(private Connection $connection)
    {
    }

    public function products(): iterable
    {
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement('SET LOCAL cursor_tuple_fraction = 1');
            $this->connection->executeStatement(
                'DECLARE sitemap_products NO SCROLL CURSOR FOR SELECT id, public_id, name, status, updated_at FROM catalog_product ORDER BY id',
            );
            do {
                $rows = $this->connection->fetchAllAssociative(\sprintf('FETCH FORWARD %d FROM sitemap_products', self::BATCH));
                foreach ($rows as $row) {
                    \assert(\is_string($row['id']) && \is_int($row['public_id']) && \is_string($row['name']) && \is_string($row['status']) && \is_string($row['updated_at']));
                    yield [
                        'id' => strtolower($row['id']),
                        'publicId' => $row['public_id'],
                        'name' => $row['name'],
                        'published' => ProductStatus::Published->value === $row['status'],
                        'updatedAt' => new \DateTimeImmutable($row['updated_at']),
                    ];
                }
            } while (self::BATCH === \count($rows));
        } finally {
            $this->connection->rollBack();
        }
    }
}
