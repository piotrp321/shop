<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

use App\Shared\Domain\Exception\Conflict;

/**
 * The document is not the current invoice of its order: a correction, or an invoice a correction to zero replaced.
 */
final class InvoiceNotCurrent extends \DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Ten dokument nie jest bieżącą fakturą zamówienia.');
    }
}
