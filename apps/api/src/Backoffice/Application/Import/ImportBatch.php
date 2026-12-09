<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

/**
 * One batch of the validation or the execution of an import job (I2, I11): routed to the Doctrine transport `jobs`, so
 * the next batch commits with the progress of the previous one.
 */
final readonly class ImportBatch
{
    public function __construct(
        public string $importId,
        public string $phase,
        public int $batch,
    ) {
    }
}
