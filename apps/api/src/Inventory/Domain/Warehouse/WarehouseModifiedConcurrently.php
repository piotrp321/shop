<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

use App\Shared\Domain\Exception\Conflict;

final class WarehouseModifiedConcurrently extends \DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Magazyn został w międzyczasie zmieniony. Odśwież go i spróbuj ponownie.');
    }
}
