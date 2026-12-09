<?php

declare(strict_types=1);

namespace App\Invoicing\Application;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * The document has no address to send it to: the retention removed the personal data of its buyer.
 */
final class InvoiceWithoutEmail extends \DomainException implements InvalidInput
{
    public function __construct()
    {
        parent::__construct('Dokument nie ma adresu e-mail nabywcy, więc nie można go wysłać.');
    }
}
