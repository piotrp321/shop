<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Many warehouses (docs/features/warehouses/spec.md, G1–G2), the schema only: the warehouses with the main one, the
 * units of a variant in a warehouse and the warehouse of a stock movement. The movement column is nullable without a
 * default, so adding it rewrites nothing and holds the lock of the table only for a moment. The units of the main
 * warehouse are copied by the next migration, in a transaction of its own.
 */
final class Version20261206150000AddWarehouses extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The tables inventory_warehouse and inventory_warehouse_stock, the main warehouse and the warehouse of a stock movement.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inventory_warehouse (id UUID NOT NULL, code VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL, priority INT NOT NULL, version INT NOT NULL, PRIMARY KEY (id), CONSTRAINT inventory_warehouse_priority_check CHECK (priority BETWEEN 1 AND 10000))');
        $this->addSql('CREATE INDEX inventory_warehouse_priority_idx ON inventory_warehouse (priority, code)');
        $this->addSql('CREATE UNIQUE INDEX inventory_warehouse_code_key ON inventory_warehouse (upper(code))');
        $this->addSql("INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES ('0193a000-0000-7000-8000-000000000001', 'GLOWNY', 'Magazyn główny', 1, 1)");
        $this->addSql('CREATE TABLE inventory_warehouse_stock (variant_id UUID NOT NULL, warehouse_id UUID NOT NULL, physical INT NOT NULL, PRIMARY KEY (variant_id, warehouse_id), CONSTRAINT inventory_warehouse_stock_physical_check CHECK (physical >= 0))');
        $this->addSql('CREATE INDEX IDX_7C9E0F4A5080ECDE ON inventory_warehouse_stock (warehouse_id)');
        $this->addSql('ALTER TABLE inventory_warehouse_stock ADD CONSTRAINT FK_7C9E0F4A5080ECDE FOREIGN KEY (warehouse_id) REFERENCES inventory_warehouse (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE inventory_stock_movement ADD warehouse_id UUID DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inventory_stock_movement DROP warehouse_id');
        $this->addSql('DROP TABLE inventory_warehouse_stock');
        $this->addSql('DROP TABLE inventory_warehouse');
    }
}
