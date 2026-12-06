<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Puts every stock with units on the shelf into the main warehouse (docs/features/warehouses/spec.md, G1–G2): one
 * INSERT … SELECT on the snapshot of its start, with no lock of the stock table, so the previous version keeps
 * reserving and receiving while it runs. A variant it changes meanwhile is levelled by the app:backfill step
 * inventory:warehouse-stock:reconcile (G3). A stock with nothing on the shelf gets no row: no row is 0.
 */
final class Version20261206150100CopyStockToMainWarehouse extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Copies the physical units of every stock into the main warehouse.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical) SELECT variant_id, '0193a000-0000-7000-8000-000000000001', physical FROM inventory_stock_item WHERE physical > 0 ON CONFLICT (variant_id, warehouse_id) DO NOTHING");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM inventory_warehouse_stock WHERE warehouse_id = '0193a000-0000-7000-8000-000000000001'");
    }
}
