<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

/**
 * Sends a queued document to KSeF (docs/features/invoicing/spec.md, "KSeF"); a document in another state is left as it
 * is. On the Doctrine transport `scheduled`.
 */
final readonly class SubmitToKsef
{
    public function __construct(public string $invoiceId)
    {
    }
}
