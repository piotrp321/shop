<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Application\InvoiceDocument;

/**
 * Sends a document to the address of its buyer with its PDF attached, synchronously: a failure of the mail transport
 * reaches the caller.
 */
interface InvoiceMailer
{
    /**
     * @throws InvoiceMailFailed the mail transport did not take the email
     */
    public function send(InvoiceDocument $document, string $email, string $pdf): void;
}
