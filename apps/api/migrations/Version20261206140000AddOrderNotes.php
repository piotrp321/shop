<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The internal notes of orders (docs/features/admin-tools/spec.md, N3): a new table, only added to, outside the
 * aggregate Order, with the index of the timeline of an order.
 */
final class Version20261206140000AddOrderNotes extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The table ordering_order_note of the internal notes of orders.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE ordering_order_note (id UUID NOT NULL, order_id UUID NOT NULL, text VARCHAR(2000) NOT NULL, staff_id VARCHAR(255) NOT NULL, staff_username VARCHAR(255) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX ordering_order_note_order_idx ON ordering_order_note (order_id, created_at, id)');
        $this->addSql('ALTER TABLE ordering_order_note ADD CONSTRAINT ordering_order_note_order_fk FOREIGN KEY (order_id) REFERENCES ordering_order (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ordering_order_note');
    }
}
