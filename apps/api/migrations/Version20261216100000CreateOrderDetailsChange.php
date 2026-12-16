<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The history of the corrections of the details of an order by staff (docs/features/order-edit/spec.md, E6): a new
 * table, empty, so its foreign key and index cost nothing on the orders; and the ledger of the links sent after a
 * correction of the e-mail address of a guest order (E10), one per correction (`<order id>/<position>`).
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
        $this->addSql("CREATE TABLE ordering_order_access_link_notification (correction VARCHAR(48) NOT NULL, kind VARCHAR(20) NOT NULL, claimed_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, sent_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, PRIMARY KEY (correction, kind), CONSTRAINT ordering_order_access_link_notification_kind_check CHECK (kind IN ('access_link')), CONSTRAINT ordering_order_access_link_notification_sent_check CHECK (sent_at IS NULL OR claimed_until IS NULL))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ordering_order_access_link_notification');
        $this->addSql('DROP TABLE ordering_order_details_change');
    }
}
