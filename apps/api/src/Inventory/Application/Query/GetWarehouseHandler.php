<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Domain\Warehouse\WarehouseId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetWarehouseHandler
{
    public function __construct(private WarehouseDirectory $warehouses)
    {
    }

    public function __invoke(GetWarehouse $query): ?WarehouseSummary
    {
        try {
            $id = WarehouseId::fromString($query->warehouseId);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $this->warehouses->find($id);
    }
}
