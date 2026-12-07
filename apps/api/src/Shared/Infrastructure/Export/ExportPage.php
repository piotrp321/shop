<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Export;

/**
 * A page of an export: the rows of the records read, the cursor after them and whether the source has no more records.
 * The cursor is returned on the last page too: it holds the snapshot of the source until the caller closes it
 * ({@see ExportSource::close()}) once the file is complete, so a retried last page still reads from the same snapshot.
 */
final readonly class ExportPage
{
    /**
     * @param list<list<string|int|null>> $rows   the cells of the rows, in the order of the header
     * @param array<string, mixed>        $cursor JSON-safe: the position after the records read and the snapshot, if any
     * @param bool                        $ended  the source has no records after this page
     */
    public function __construct(
        public array $rows,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
