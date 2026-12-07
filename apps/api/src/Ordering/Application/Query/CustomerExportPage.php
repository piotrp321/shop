<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * A page of the export of the customer list: its customers as items of the list, the cursor after them (the cursor it was
 * read after when it is empty) and whether the customers ended.
 */
final readonly class CustomerExportPage
{
    /**
     * @param list<BackofficeCustomerListItem> $items
     * @param array<string, mixed>             $cursor
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
