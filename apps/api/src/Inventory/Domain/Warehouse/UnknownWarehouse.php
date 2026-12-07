<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A stock change names a warehouse that does not exist. The controllers put it at the `warehouseId` of the body.
 */
final class UnknownWarehouse extends \DomainException implements InvalidInput
{
    public function __construct()
    {
        parent::__construct('Magazyn nie istnieje.');
    }
}
