<?php

declare(strict_types=1);

namespace App\Invoicing\Application;

use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceKind;

/**
 * A document as its PDF and its email show it: the document and, for a correction, the invoice it corrects (its number,
 * its date and, for a correction of the buyer, the data before; F12).
 */
final readonly class InvoiceDocument
{
    public function __construct(public Invoice $invoice, public ?Invoice $corrected)
    {
    }

    public function isCorrection(): bool
    {
        return InvoiceKind::Correction === $this->invoice->kind();
    }

    /**
     * The name of the PDF file: the number with dashes for the slashes, e.g. FV-2026-12-000001.pdf.
     */
    public function fileName(): string
    {
        return str_replace('/', '-', $this->invoice->number()->toString()).'.pdf';
    }

    /**
     * "Faktura nr … do zamówienia …" or "Faktura korygująca nr … do zamówienia …" (F11).
     */
    public function title(): string
    {
        return \sprintf(
            '%s nr %s do zamówienia %s',
            $this->isCorrection() ? 'Faktura korygująca' : 'Faktura',
            $this->invoice->number()->toString(),
            $this->invoice->order()->orderNumber,
        );
    }
}
