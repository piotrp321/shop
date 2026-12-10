<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\ListedReturnRequest;

/**
 * A page of the export of the list of the return and complaint requests: its requests as rows of the list, the cursor
 * after them (the cursor it was read after when it is empty) and whether the requests ended.
 */
final readonly class ReturnRequestExportPage
{
    /**
     * @param list<ListedReturnRequest> $items
     * @param array<string, mixed>      $cursor
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
