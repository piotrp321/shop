<?php

declare(strict_types=1);

namespace App\Invoicing\Application;

use App\Invoicing\Application\Port\InvoiceMailer;
use App\Invoicing\Application\Port\InvoiceMailFailed;
use App\Invoicing\Application\Port\InvoicePdf;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceNotFound;

/**
 * A staff member sends a document to its buyer again (docs/features/invoicing/spec.md, F15): the same email and PDF as
 * after the issue, at once, every time it is asked for (the route has a limit per document). It records nothing
 * itself (ResendInvoiceByStaffHandler writes the audit entry around it): the email after the issue stays sent once.
 */
final readonly class ResendInvoice
{
    public function __construct(private InvoiceDocuments $documents, private InvoicePdf $pdf, private InvoiceMailer $mailer)
    {
    }

    /**
     * @return string the address the document went to
     *
     * @throws InvoiceNotFound
     * @throws InvoiceWithoutEmail
     * @throws InvoiceMailFailed
     */
    public function send(InvoiceId $id): string
    {
        $document = $this->documents->of($id) ?? throw new InvoiceNotFound();
        $email = $document->invoice->buyerEmail() ?? throw new InvoiceWithoutEmail();
        $this->mailer->send($document, $email, $this->pdf->render($document));

        return $email;
    }
}
