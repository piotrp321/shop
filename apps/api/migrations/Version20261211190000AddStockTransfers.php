<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stock transfers between warehouses (docs/features/stock-transfers/spec.md): two new tables, nothing else changes.
 */
final class Version20261211190000AddStockTransfers extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The tables inventory_stock_transfer and inventory_stock_transfer_line.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inventory_stock_transfer (number BIGINT GENERATED ALWAYS AS IDENTITY (START WITH 1 MAXVALUE 9007199254740991) NOT NULL, idempotency_key VARCHAR(100) NOT NULL, status VARCHAR(16) NOT NULL, note VARCHAR(500) DEFAULT NULL, line_count INT NOT NULL, total_quantity INT NOT NULL, version INT NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, created_by VARCHAR(255) DEFAULT NULL, dispatched_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, dispatched_by VARCHAR(255) DEFAULT NULL, received_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, received_by VARCHAR(255) DEFAULT NULL, cancelled_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, cancelled_by VARCHAR(255) DEFAULT NULL, id UUID NOT NULL, source_warehouse_id UUID NOT NULL, destination_warehouse_id UUID NOT NULL, PRIMARY KEY (id), CONSTRAINT inventory_stock_transfer_warehouses_check CHECK (source_warehouse_id <> destination_warehouse_id))');
        $this->addSql('CREATE INDEX inventory_stock_transfer_status_number_idx ON inventory_stock_transfer (status, number)');
        $this->addSql('CREATE INDEX inventory_stock_transfer_source_number_idx ON inventory_stock_transfer (source_warehouse_id, number)');
        $this->addSql('CREATE INDEX inventory_stock_transfer_destination_number_idx ON inventory_stock_transfer (destination_warehouse_id, number)');
        $this->addSql('CREATE UNIQUE INDEX inventory_stock_transfer_number_key ON inventory_stock_transfer (number)');
        $this->addSql('CREATE UNIQUE INDEX inventory_stock_transfer_idempotency_key_key ON inventory_stock_transfer (idempotency_key)');
        $this->addSql('CREATE INDEX IDX_B541CC44866A3066 ON inventory_stock_transfer (source_warehouse_id)');
        $this->addSql('CREATE INDEX IDX_B541CC44E1AE3711 ON inventory_stock_transfer (destination_warehouse_id)');
        $this->addSql('CREATE TABLE inventory_stock_transfer_line (variant_id UUID NOT NULL, quantity INT NOT NULL, sku VARCHAR(100) NOT NULL, product_id UUID NOT NULL, product_name VARCHAR(255) NOT NULL, variant_label VARCHAR(255) NOT NULL, transfer_id UUID NOT NULL, PRIMARY KEY (transfer_id, variant_id))');
        $this->addSql('CREATE INDEX inventory_stock_transfer_line_variant_idx ON inventory_stock_transfer_line (variant_id)');
        $this->addSql('CREATE INDEX IDX_F533D6D0537048AF ON inventory_stock_transfer_line (transfer_id)');
        $this->addSql('ALTER TABLE inventory_stock_transfer ADD CONSTRAINT FK_B541CC44866A3066 FOREIGN KEY (source_warehouse_id) REFERENCES inventory_warehouse (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE inventory_stock_transfer ADD CONSTRAINT FK_B541CC44E1AE3711 FOREIGN KEY (destination_warehouse_id) REFERENCES inventory_warehouse (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE inventory_stock_transfer_line ADD CONSTRAINT FK_F533D6D0537048AF FOREIGN KEY (transfer_id) REFERENCES inventory_stock_transfer (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE inventory_stock_transfer_line');
        $this->addSql('DROP TABLE inventory_stock_transfer');
    }
}
