<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Command\CategoryReindexRun;
use App\Catalog\Application\Port\CategoryReindexRuns;
use App\Catalog\Domain\Category\CategoryId;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * The runs of the reindexing of category subtrees by DBAL on the connection of the transaction of command.bus (the
 * record only defines the schema): the lock is an explicit SELECT … FOR UPDATE, which always reads the committed row,
 * so the second of two concurrent deliveries of a batch sees the number the first committed. The batches written by
 * the workers of the index are counted once in `catalog_category_reindex_batch`.
 */
final readonly class DbalCategoryReindexRuns implements CategoryReindexRuns
{
    public function __construct(private Connection $connection)
    {
    }

    public function start(CategoryId $categoryId): string
    {
        $runId = Uuid::v7()->toRfc4122();
        $this->connection->executeStatement(
            'INSERT INTO catalog_category_reindex (id, category_id, cursor, next_batch, finished_at) VALUES (?, ?, NULL, 0, NULL)',
            [$runId, $categoryId->toString()],
        );

        return $runId;
    }

    public function startForParameter(string $parameterKey): string
    {
        $runId = Uuid::v7()->toRfc4122();
        $this->connection->executeStatement(
            'INSERT INTO catalog_category_reindex (id, parameter_key, cursor, next_batch, finished_at) VALUES (?, ?, NULL, 0, NULL)',
            [$runId, $parameterKey],
        );

        return $runId;
    }

    public function startPriceRefresh(CategoryId $categoryId): string
    {
        $runId = Uuid::v7()->toRfc4122();
        $this->connection->executeStatement(
            'INSERT INTO catalog_category_reindex (id, category_id, price_refresh, cursor, next_batch, finished_at) VALUES (?, ?, true, NULL, 0, NULL)',
            [$runId, $categoryId->toString()],
        );

        return $runId;
    }

    public function lock(string $runId): ?CategoryReindexRun
    {
        // Outside a transaction the lock would end with its own statement and guard nothing.
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('The lock of a reindexing run needs the transaction of its batch.');
        }

        return $this->read($runId, ' FOR UPDATE');
    }

    public function find(string $runId): ?CategoryReindexRun
    {
        return $this->read($runId, '');
    }

    public function closeBatches(string $runId, int $total): void
    {
        $this->connection->executeStatement('UPDATE catalog_category_reindex SET total_batches = ? WHERE id = ?', [$total, $runId]);
    }

    public function settleBatch(string $runId, int $batch): bool
    {
        $counted = $this->connection->executeStatement(
            'INSERT INTO catalog_category_reindex_batch (run_id, batch) VALUES (?, ?) ON CONFLICT DO NOTHING',
            [$runId, $batch],
        );
        if (0 === $counted) {
            return false;
        }
        $this->connection->executeStatement('UPDATE catalog_category_reindex SET done_batches = done_batches + 1 WHERE id = ?', [$runId]);

        return true;
    }

    public function advance(string $runId, string $cursor, int $nextBatch): void
    {
        $this->connection->executeStatement(
            'UPDATE catalog_category_reindex SET cursor = ?, next_batch = ? WHERE id = ?',
            [strtolower($cursor), $nextBatch, $runId],
        );
    }

    public function finish(string $runId, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'UPDATE catalog_category_reindex SET finished_at = ? WHERE id = ?',
            [$at->format('Y-m-d H:i:sP'), $runId],
        );
    }

    private function read(string $runId, string $suffix): ?CategoryReindexRun
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, category_id, parameter_key, price_refresh, cursor, next_batch, total_batches, done_batches, finished_at IS NOT NULL AS finished FROM catalog_category_reindex WHERE id = ?'.$suffix,
            [$runId],
        );
        if (false === $row) {
            return null;
        }
        \assert(\is_string($row['id']) && (null === $row['category_id'] || \is_string($row['category_id'])) && (null === $row['cursor'] || \is_string($row['cursor'])));
        \assert(null === $row['parameter_key'] || \is_string($row['parameter_key']));
        \assert(\is_int($row['next_batch']) && \is_bool($row['finished']) && \is_bool($row['price_refresh']));
        \assert((null === $row['total_batches'] || \is_int($row['total_batches'])) && \is_int($row['done_batches']));

        return new CategoryReindexRun($row['id'], $row['category_id'], $row['cursor'], $row['next_batch'], $row['finished'], $row['parameter_key'], $row['price_refresh'], $row['total_batches'], $row['done_batches']);
    }
}
