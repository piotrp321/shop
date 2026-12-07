<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

use App\Shared\Domain\Exception\Conflict;

final class WarehouseCodeTaken extends \DomainException implements Conflict
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Magazyn o tym kodzie już istnieje.', 0, $previous);
    }
}
