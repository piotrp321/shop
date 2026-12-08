<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

/**
 * Asks KSeF about a sent document (docs/features/invoicing/spec.md, "KSeF"); a document in another state than
 * `pending` is left as it is. On the Doctrine transport `scheduled`, delayed.
 */
final readonly class CheckKsefStatus
{
    public function __construct(public string $invoiceId)
    {
    }
}
