<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * One batch of the chain of an export job (E7): routed to the Doctrine transport `jobs` and sent on `indexing.bus`, the
 * bus without a transaction around the handler, because a batch commits its claim, reads and uploads outside a
 * transaction and commits its result. Sent in the transaction that created the job or finished the previous batch.
 * $batch is the number the job expects next; a copy with another number, or one of a finished job, has no effect.
 */
final readonly class ExportBatch
{
    public function __construct(
        public string $exportId,
        public int $batch,
    ) {
    }
}
