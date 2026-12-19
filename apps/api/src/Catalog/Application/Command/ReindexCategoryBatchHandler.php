<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Port\CategoryReindexBatches;
use App\Catalog\Application\Port\CategoryReindexRuns;
use App\Catalog\Application\Port\ParameterProductIds;
use App\Catalog\Application\Port\ProductRefreshBatches;
use App\Catalog\Application\Port\SubtreeProductIds;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Category\CategoryId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * One step of the chain that reindexes a category subtree (spec ADMIN-FEATURES, 4 "Odświeżenie sklepu
 * i reindeksacja"), a price refresh of a subtree (docs/features/promotions/spec.md, R9) or the products with a
 * parameter whose filterable state changed (spec SEARCH-COMPLETENESS), in one transaction of command.bus:
 *
 * - the row of the run is locked first, so a second copy of the step waits for the first and then sees the number it
 *   committed: a step other than the next one, or one of a finished or unknown run, ends without effect;
 * - a step of a subtree reads the next $scanSize product ids after the cursor from the search index (no SQL index
 *   needed, and the cost of a step does not depend on the size of the catalog) and does not write them: it sends them
 *   in batches of $batchSize to `indexing` ({@see ProductRefreshBatches}), where the workers of the index write them in
 *   parallel (ProductIndexing::reindexMany: one read of the products, one of their offers and one _bulk; the external
 *   version of the documents makes a repeated write harmless) and count them
 *   ({@see SettleCategoryReindexBatchHandler}); a product the database no longer has is passed over. The steps are
 *   serial only because the cursor needs the page before, the writes are not;
 * - the step saves the cursor and the number of the next step and sends its message in the same transaction; the step
 *   with fewer than $scanSize products is the last one and sets the total of the batches. The run is complete when the
 *   total is set and every batch is counted, which the last step or the last batch sees under the lock of the row, and
 *   the completion finishes the run and invalidates the catalog in the store again ({@see CategoryReindexCompletion});
 * - the products with a parameter come from the database instead (ParameterProductIds: the index has only the
 *   filterable ones) and the step writes them itself: a page of $scanSize products scanned per step, at most $batchSize
 *   of them written, the cursor being the last one scanned; the empty step completes the run.
 *
 * A failure is retried by the transport (`jobs` for a step, `indexing` for a batch), then the message goes to `failed`
 * with the error in the log; a permanent failure of the index (SearchIndexError), from the query of the subtree or
 * from a write, goes to `failed` at once. The run stays unfinished and `catalog:reindex` repairs the index.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ReindexCategoryBatchHandler
{
    public const int BATCH_SIZE = 500;
    public const int SCAN_SIZE = 5000;

    public function __construct(
        private CategoryReindexRuns $runs,
        private SubtreeProductIds $subtree,
        private ParameterProductIds $withParameter,
        private ProductIndexing $indexing,
        private CategoryReindexBatches $batches,
        private ProductRefreshBatches $refreshBatches,
        private CategoryReindexCompletion $completion,
        private int $batchSize = self::BATCH_SIZE,
        private int $scanSize = self::SCAN_SIZE,
    ) {
    }

    /**
     * @throws SearchUnavailable|OfferFactsUnavailable a transient failure; the transport retries the step
     * @throws UnrecoverableMessageHandlingException   a permanent failure of the index; the message goes to `failed`
     * @throws \RuntimeException                       Varnish did not take the invalidation; the step is retried
     */
    public function __invoke(ReindexCategoryBatch $message): void
    {
        $run = $this->runs->lock($message->runId);
        // A run with a total has had its last step: its batches are sent, and another scan could change the total.
        if (null === $run || $run->finished || $message->batch !== $run->nextBatch || null !== $run->totalBatches) {
            return;
        }

        if (null === $run->parameterKey) {
            $this->fanOut($run);
        } else {
            $this->reindexWithParameter($run, $run->parameterKey);
        }
    }

    /**
     * A step of the run of a subtree (a reindexing after a rename or a move, or a price refresh): the next $scanSize
     * products of the subtree go to `indexing` in batches of $batchSize, whose workers write them in parallel and count
     * them; a step with fewer products is the last one and sets the total, which completes the run when every batch is
     * already counted.
     *
     * @throws UnrecoverableMessageHandlingException a permanent failure of the query of the subtree
     */
    private function fanOut(CategoryReindexRun $run): void
    {
        \assert(null !== $run->categoryId);
        try {
            $productIds = $this->subtree->after(CategoryId::fromString($run->categoryId), $run->cursor, $this->scanSize);
        } catch (SearchIndexError $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
        }
        // Every step before the last has $scanSize products, so its batches take the same numbers on a repeated step.
        $first = $run->nextBatch * intdiv($this->scanSize + $this->batchSize - 1, $this->batchSize);
        $chunks = array_chunk($productIds, max(1, $this->batchSize));
        foreach ($chunks as $i => $chunk) {
            $this->refreshBatches->send($run->id, $first + $i, $chunk);
        }

        if (\count($productIds) < $this->scanSize) {
            $total = $first + \count($chunks);
            $this->runs->closeBatches($run->id, $total);
            if ($run->doneBatches === $total) {
                $this->completion->complete($run);
            }

            return;
        }

        $this->runs->advance($run->id, $productIds[\count($productIds) - 1], $run->nextBatch + 1);
        $this->batches->send($run->id, $run->nextBatch + 1);
    }

    /**
     * A step of the run of the products with a parameter: written by the step itself, one after another.
     *
     * @throws UnrecoverableMessageHandlingException a permanent failure of the index
     */
    private function reindexWithParameter(CategoryReindexRun $run, string $parameterKey): void
    {
        try {
            [$productIds, $cursor] = $this->withParameter->after($parameterKey, $run->cursor, $this->scanSize, $this->batchSize);
            if ([] !== $productIds) {
                // A stale document ends like a written one: the index holds a newer read.
                $this->indexing->reindexMany($productIds);
            }
        } catch (SearchIndexError $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
        }

        if (null === $cursor) {
            $this->completion->complete($run);

            return;
        }

        $this->runs->advance($run->id, $cursor, $run->nextBatch + 1);
        $this->batches->send($run->id, $run->nextBatch + 1);
    }
}
