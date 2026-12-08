<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

use App\Shared\Domain\Exception\Conflict;

/**
 * The invoice changed since it was read: the version it was read at is no longer stored.
 */
final class InvoiceModifiedConcurrently extends \DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Faktura została w międzyczasie zmieniona.');
    }
}
