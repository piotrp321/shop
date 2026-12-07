<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Import;

/**
 * A unit of an import file: one row, or the consecutive rows of one product.
 */
final readonly class ImportUnit
{
    /**
     * @param non-empty-array<int, array<string, string>> $rows the cells of the rows by their spreadsheet number
     */
    public function __construct(public array $rows)
    {
    }

    public function firstRow(): int
    {
        return array_key_first($this->rows);
    }
}
