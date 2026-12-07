<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

/**
 * Issue the invoice of a shipped order (D3), unless the order has one already.
 */
final readonly class IssueInvoiceForOrder
{
    public function __construct(public string $orderId)
    {
    }
}
