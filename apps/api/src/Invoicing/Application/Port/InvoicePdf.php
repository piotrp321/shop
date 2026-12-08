<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Application\InvoiceDocument;

/**
 * The PDF of a document (D8, F12), made on demand at each download and email; never stored.
 */
interface InvoicePdf
{
    /**
     * @return string the bytes of the PDF
     */
    public function render(InvoiceDocument $document): string;
}
