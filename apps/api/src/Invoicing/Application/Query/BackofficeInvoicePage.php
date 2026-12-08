<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

use App\Shared\Domain\BoundedCount;

/**
 * A page of the invoice list of the panel. $total counts the whole list (up to 10 000) on the first page only, null
 * on the next ones.
 */
final readonly class BackofficeInvoicePage
{
    /**
     * @param list<BackofficeInvoiceListItem> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?BoundedCount $total,
    ) {
    }
}
