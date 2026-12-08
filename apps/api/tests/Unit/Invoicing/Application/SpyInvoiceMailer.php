<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Application;

use App\Invoicing\Application\InvoiceDocument;
use App\Invoicing\Application\Port\InvoiceMailer;

final class SpyInvoiceMailer implements InvoiceMailer
{
    /** @var list<array{string, string, string}> the number, the address and the PDF of each email */
    public array $sent = [];

    public function send(InvoiceDocument $document, string $email, string $pdf): void
    {
        $this->sent[] = [$document->invoice->number()->toString(), $email, $pdf];
    }
}
