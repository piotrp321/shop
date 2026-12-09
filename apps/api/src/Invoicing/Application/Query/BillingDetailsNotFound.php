<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

use App\Shared\Domain\Exception\NotFound;

final class BillingDetailsNotFound extends \RuntimeException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Brak zapamiętanych danych do faktury.');
    }
}
