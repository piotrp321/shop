<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * The warehouse chosen for the restock of a returned order does not exist; nothing is received. The controller puts
 * it at the `warehouseId` of the body.
 */
final class ReturnedWarehouseMissing extends \DomainException implements InvalidInput
{
    public function __construct()
    {
        parent::__construct('Magazyn nie istnieje.');
    }
}
