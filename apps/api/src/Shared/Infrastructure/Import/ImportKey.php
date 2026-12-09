<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Import;

/**
 * A key that one unit of a file may hold only once (I12), e.g. the SKU after its normalisation: the column it comes
 * from, the row that holds it and its value as the report names it.
 */
final readonly class ImportKey
{
    public function __construct(
        public string $key,
        public int $row,
        public string $column,
        public string $value,
    ) {
    }
}
