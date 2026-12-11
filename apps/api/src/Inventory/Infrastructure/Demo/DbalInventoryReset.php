<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Demo;

use App\Inventory\Application\Port\InventoryReset;
use App\Inventory\Domain\Warehouse\Warehouse;
use Doctrine\DBAL\Connection;

final readonly class DbalInventoryReset implements InventoryReset
{
    public function __construct(private Connection $connection)
    {
    }

    public function reset(): void
    {
        $this->connection->executeStatement('TRUNCATE inventory_stock_transfer_line, inventory_stock_transfer, inventory_reservation_line, inventory_reservation, inventory_stock_movement, inventory_warehouse_stock, inventory_stock_item RESTART IDENTITY');
        // The main warehouse is part of the schema (its migration): it stays, as it was created.
        $this->connection->executeStatement("UPDATE inventory_warehouse SET code = 'GLOWNY', name = 'Magazyn główny', priority = 1, version = 1 WHERE id = ?", [Warehouse::MAIN_ID]);
        $this->connection->executeStatement('DELETE FROM inventory_warehouse WHERE id <> ?', [Warehouse::MAIN_ID]);
        // The record of a full verification (demo-data:verify) is about data that is gone now.
        $this->connection->executeStatement('DELETE FROM demo_data_verification');
    }
}
