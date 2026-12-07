<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

/**
 * A page of the export of the refunds of payments: its refunds as rows of the list, the cursor after them (the cursor it
 * was read after when it is empty) and whether the refunds ended.
 */
final readonly class PaymentRefundExportPage
{
    /**
     * @param list<PaymentRefundView> $items
     * @param array<string, mixed>    $cursor
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
