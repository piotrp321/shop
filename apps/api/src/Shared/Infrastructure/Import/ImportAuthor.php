<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Import;

/**
 * Who imports: the staff member who started the job (the author of the changes, e.g. in the history of a price) and
 * the job.
 */
final readonly class ImportAuthor
{
    public function __construct(
        public string $staffId,
        public string $staffName,
        public string $importId,
    ) {
    }
}
