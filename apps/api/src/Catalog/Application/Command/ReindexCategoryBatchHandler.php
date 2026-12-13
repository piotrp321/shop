<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Port\CategoryReindexBatches;
use App\Catalog\Application\Port\CategoryReindexRuns;
use App\Catalog\Application\Port\Clock;
use App\Catalog\Application\Port\ParameterProductIds;
use App\Catalog\Application\Port\ProductRefreshBatches;
use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Catalog\Application\Port\SubtreeProductIds;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Category\CategoryId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * One batch of the chain that reindexes a category subtree (spec ADMIN-FEATURES, 4 "Odświeżenie sklepu
 * i reindeksacja") or the products with a parameter whose filterable state changed (spec SEARCH-COMPLETENESS), in one
 * transaction of command.bus:
 *
 * - the row of the run is locked first, so a second copy of the batch waits for the first and then sees the number it
 *   committed: a batch other than the next one, or one of a finished or unknown run, ends without effect;
 * - the next products of the subtree after the cursor come from the search index (no SQL index needed, and the cost
 *   of a batch does not depend on the size of the catalog), written by ProductIndexing::reindexMany with one read of
 *   the products, one of their offers and one _bulk (the external version of the documents makes a repeated write
 *   harmless); a product the database no longer has is passed over; the products with a parameter come from the
 *   database instead (ParameterProductIds: the index has only the filterable ones), a page of $scanSize products
 *   scanned per batch, at most $batchSize of them written, the cursor being the last one scanned;
 * - the cursor and the number of the next batch are saved and its message sent in the same transaction;
 * - the empty batch finishes the run and invalidates the catalog in the store again (the first invalidation came
 *   with the change, before the documents were rewritten). A failed invalidation throws, so the finish is rolled back
 *   and the retry of the batch tries both again.
 *
 * A failure is retried by the transport `jobs`, then the message goes to `failed` with the error in the log; a permanent
 * failure of the index (SearchIndexError), from the query of the subtree or from a write, goes to `failed` at once. The run
 * stays unfinished and `catalog:reindex` repairs the index.
 *
 * A price refresh (a category promotion started or ended, docs/features/promotions/spec.md R9) is the same chain, but
 * each step only reads $scanSize products of the subtree and sends them to `indexing` (fanOut), so the workers of the
 * index write them in parallel and the step stays short.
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
        private StorefrontCatalogCache $storefront,
        private Clock $clock,
        private int $batchSize = self::BATCH_SIZE,
        private int $scanSize = self::SCAN_SIZE,
    ) {
    }

    /**
     * @throws SearchUnavailable|OfferFactsUnavailable a transient failure; the transport retries the batch
     * @throws UnrecoverableMessageHandlingException   a permanent failure of the index; the message goes to `failed`
     * @throws \RuntimeException                       Varnish did not take the invalidation; the batch is retried
     */
    public function __invoke(ReindexCategoryBatch $message): void
    {
        $run = $this->runs->lock($message->runId);
        if (null === $run || $run->finished || $message->batch !== $run->nextBatch) {
            return;
        }

        if ($run->priceRefresh) {
            $this->fanOut($run);

            return;
        }

        try {
            if (null === $run->parameterKey) {
                \assert(null !== $run->categoryId);
                $productIds = $this->subtree->after(CategoryId::fromString($run->categoryId), $run->cursor, $this->batchSize);
                $cursor = [] === $productIds ? null : $productIds[\count($productIds) - 1];
            } else {
                [$productIds, $cursor] = $this->withParameter->after($run->parameterKey, $run->cursor, $this->scanSize, $this->batchSize);
            }
            if ([] !== $productIds) {
                // A stale document ends like a written one: the index holds a newer read.
                $this->indexing->reindexMany($productIds);
            }
        } catch (SearchIndexError $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
        }

        if (null === $cursor) {
            $this->runs->finish($run->id, $this->clock->now());
            $this->storefront->invalidateCatalog();

            return;
        }

        $this->runs->advance($run->id, $cursor, $run->nextBatch + 1);
        $this->batches->send($run->id, $run->nextBatch + 1);
    }

    /**
     * A step of a price refresh: the next $scanSize products of the subtree go to `indexing` in batches of $batchSize,
     * whose workers reindex them and invalidate their pages; a step with fewer products is the last one. The catalog is
     * not invalidated: only the prices of these products changed.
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
        foreach (array_chunk($productIds, max(1, $this->batchSize)) as $i => $chunk) {
            $this->refreshBatches->send($run->id, $run->nextBatch * intdiv($this->scanSize + $this->batchSize - 1, $this->batchSize) + $i, $chunk);
        }

        if (\count($productIds) < $this->scanSize) {
            $this->runs->finish($run->id, $this->clock->now());

            return;
        }

        $this->runs->advance($run->id, $productIds[\count($productIds) - 1], $run->nextBatch + 1);
        $this->batches->send($run->id, $run->nextBatch + 1);
    }
}
