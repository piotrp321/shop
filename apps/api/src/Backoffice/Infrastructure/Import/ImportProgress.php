<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Import;

/**
 * What one batch of the validation adds to its job (I3): the position after its last read record and the counts.
 */
final readonly class ImportProgress
{
    public function __construct(
        public int $byteOffset,
        public int $rowNumber,
        public int $rows = 0,
        public int $invalidRows = 0,
        public int $created = 0,
        public int $changed = 0,
        public int $unchanged = 0,
    ) {
    }
}
