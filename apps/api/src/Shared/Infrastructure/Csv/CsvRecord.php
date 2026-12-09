<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Csv;

/**
 * A record of an import file: its spreadsheet row number, the byte of the stream right after it, and either the read
 * cells by column name or the Polish reason the record is not valid.
 */
final readonly class CsvRecord
{
    /**
     * @param array<string, string>|null $cells
     */
    public function __construct(
        public int $number,
        public int $end,
        public ?array $cells,
        public ?string $error,
    ) {
    }
}
