<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

/**
 * A staff member sends a document to its buyer again (docs/features/invoicing/spec.md, F15).
 */
final readonly class ResendInvoiceByStaff
{
    public function __construct(public string $invoiceId)
    {
    }
}
