<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * A page of the export of the order list: its orders as items of the list, the cursor after them (the cursor it was read
 * after when it is empty) and whether the orders ended.
 */
final readonly class OrderExportPage
{
    /**
     * @param list<BackofficeOrderListItem> $items
     * @param array<string, mixed>          $cursor
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
