<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

use App\Shared\Domain\Exception\NotFound;

final class WarehouseNotFound extends \DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Magazyn nie istnieje.');
    }
}
