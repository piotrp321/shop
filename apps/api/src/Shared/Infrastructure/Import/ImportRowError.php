<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Import;

/**
 * An error of the report (I13): the spreadsheet row, the column (empty for the whole row) and the Polish reason.
 */
final readonly class ImportRowError
{
    public function __construct(
        public int $row,
        public string $column,
        public string $reason,
    ) {
    }
}
