<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

/**
 * Queues a rejected document for KSeF again (the action of the panel, docs/features/invoicing/spec.md, F15).
 */
final readonly class RetryKsefSubmission
{
    public function __construct(public string $invoiceId)
    {
    }
}
