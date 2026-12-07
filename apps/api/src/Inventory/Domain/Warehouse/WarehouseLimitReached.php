<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

use App\Shared\Domain\Exception\InvalidInput;

final class WarehouseLimitReached extends \DomainException implements InvalidInput
{
    public function __construct()
    {
        parent::__construct(\sprintf('Osiągnięto limit %d magazynów.', Warehouse::LIMIT));
    }
}
