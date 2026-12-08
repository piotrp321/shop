<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

use App\Shared\Domain\Exception\NotFound;

final class InvoiceNotFound extends \DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Nie ma takiego dokumentu.');
    }
}
