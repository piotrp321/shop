<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

use App\Shared\Domain\Exception\Conflict;

final class StockTransferModifiedConcurrently extends \DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Przesunięcie zostało w międzyczasie zmienione. Odśwież je i spróbuj ponownie.');
    }
}
