<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

use App\Shared\Domain\Exception\NotFound;

final class StockTransferNotFound extends \DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Przesunięcie nie istnieje.');
    }
}
