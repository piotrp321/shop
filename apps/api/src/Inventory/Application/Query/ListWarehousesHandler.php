<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\WarehouseDirectory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListWarehousesHandler
{
    public function __construct(private WarehouseDirectory $warehouses)
    {
    }

    /**
     * @return list<WarehouseSummary>
     */
    public function __invoke(ListWarehouses $query): array
    {
        return $this->warehouses->all();
    }
}
