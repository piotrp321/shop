<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Import;

use App\Shared\Infrastructure\Csv\CsvRecord;

/**
 * The whole units read from one range of the source (F6) and the position after them: the byte of the source and the
 * row number of their last record, or the end of the source when the range reached it.
 */
final readonly class ImportRange
{
    /**
     * @param list<non-empty-list<CsvRecord>> $units the records of each unit, in the order of the file
     */
    public function __construct(
        public array $units,
        public int $byteOffset,
        public int $rowNumber,
        public bool $ended,
    ) {
    }
}
