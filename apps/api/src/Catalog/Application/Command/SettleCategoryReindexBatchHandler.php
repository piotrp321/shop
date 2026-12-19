<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Port\CategoryReindexRuns;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Counts a batch of a reindexing run that the workers of the index wrote, in one transaction of command.bus: the row of
 * the run is locked first, so the last of the batches and the last step of the producer, which sets the total, never
 * both miss the end: exactly one of them sees every batch counted and completes the run
 * ({@see CategoryReindexCompletion}). A batch of a finished or unknown run, one the run already counted or a number
 * beyond its total ends without effect. A failed completion throws, so the count is rolled back and the retry of the
 * batch counts and completes again (writing its documents once more is harmless).
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class SettleCategoryReindexBatchHandler
{
    public function __construct(
        private CategoryReindexRuns $runs,
        private CategoryReindexCompletion $completion,
    ) {
    }

    /**
     * @throws \RuntimeException Varnish did not take the invalidation of the end of the run; the batch is retried
     */
    public function __invoke(SettleCategoryReindexBatch $message): void
    {
        $run = $this->runs->lock($message->runId);
        if (null === $run || $run->finished || (null !== $run->totalBatches && $message->batch >= $run->totalBatches)) {
            return;
        }
        if (!$this->runs->settleBatch($run->id, $message->batch)) {
            return;
        }

        if (null !== $run->totalBatches && $run->doneBatches + 1 === $run->totalBatches) {
            $this->completion->complete($run);
        }
    }
}
