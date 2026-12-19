<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Command\CategoryReindexRun;
use App\Catalog\Domain\Category\CategoryId;

/**
 * The runs of the reindexing of category subtrees and of the products with a parameter (catalog_category_reindex). Every method writes or locks in the
 * caller's transaction (command.bus).
 */
interface CategoryReindexRuns
{
    /**
     * A new run of the subtree, without a cursor, expecting batch 0.
     *
     * @return string the id of the run
     */
    public function start(CategoryId $categoryId): string;

    /**
     * A new run of the products with the parameter, without a cursor, expecting batch 0.
     *
     * @param string $parameterKey the comparison key of the name (ProductParameter::keyOfName())
     *
     * @return string the id of the run
     */
    public function startForParameter(string $parameterKey): string;

    /**
     * A new price refresh of the subtree, without a cursor, expecting batch 0.
     *
     * @return string the id of the run
     */
    public function startPriceRefresh(CategoryId $categoryId): string;

    /**
     * The run, its row locked until the end of the transaction, so concurrent deliveries of a batch go one after
     * another; null when there is no such run (the demo seed empties the table).
     *
     * @throws \LogicException outside a transaction, where the lock would guard nothing
     */
    public function lock(string $runId): ?CategoryReindexRun;

    /**
     * The run without a lock, for the workers of the index, which write a batch outside any transaction; null when
     * there is no such run.
     */
    public function find(string $runId): ?CategoryReindexRun;

    /**
     * The producer sent its last batch: the run has $total batches in all. In the lock of the run.
     */
    public function closeBatches(string $runId, int $total): void;

    /**
     * The workers wrote the batch: counts it once (a repeated delivery counts nothing). In the lock of the run.
     *
     * @return bool whether the batch was counted now
     */
    public function settleBatch(string $runId, int $batch): bool;

    /**
     * The batch is done: the last product id it reindexed and the number of the batch that comes next.
     */
    public function advance(string $runId, string $cursor, int $nextBatch): void;

    public function finish(string $runId, \DateTimeImmutable $at): void;
}
