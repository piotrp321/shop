<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The history of the corrections of the details of an order by staff (docs/features/order-edit/spec.md, E6): a new
 * table, empty, so its foreign key and index cost nothing on the orders.
 */
final class Version20261216100000CreateOrderDetailsChange extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The history of the corrections of the details of an order by staff.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE ordering_order_details_change (order_id UUID NOT NULL, position INT NOT NULL, occurred_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, staff_id VARCHAR(255) NOT NULL, staff_username VARCHAR(255) NOT NULL, changes JSONB NOT NULL, PRIMARY KEY (order_id, position))');
        $this->addSql('CREATE INDEX ordering_order_details_change_order_id_idx ON ordering_order_details_change (order_id)');
        $this->addSql('ALTER TABLE ordering_order_details_change ADD CONSTRAINT ordering_order_details_change_order_fk FOREIGN KEY (order_id) REFERENCES ordering_order (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE ordering_order_details_change ADD CONSTRAINT ordering_order_details_change_position_check CHECK (position >= 0)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ordering_order_details_change');
    }
}
