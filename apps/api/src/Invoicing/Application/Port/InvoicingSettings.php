<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

/**
 * The settings of the shop as Configuration holds them now.
 */
interface InvoicingSettings
{
    public function forIssue(): IssueSettings;

    /**
     * Whether the local KSeF rejects every document (docs/features/invoicing/spec.md, D9), to show the rejections.
     */
    public function simulatesKsefRejections(): bool;
}
