<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

/**
 * A worker of the index wrote a batch of a reindexing run ($batch is its number in the run): the run counts it once.
 * Dispatched by the worker on command.bus, not routed, so it is handled at once in its own transaction.
 */
final readonly class SettleCategoryReindexBatch
{
    public function __construct(
        public string $runId,
        public int $batch,
    ) {
    }
}
