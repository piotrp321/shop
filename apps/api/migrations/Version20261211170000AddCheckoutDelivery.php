<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211170000AddCheckoutDelivery extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Saved addresses of customers, the kind of a delivery method, pickup points and the copy of a pickup point in ordering_order (docs/features/checkout-delivery/spec.md); its CHECK constraint NOT VALID.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE customer_address (id UUID NOT NULL, customer_id VARCHAR(255) NOT NULL, full_name VARCHAR(100) NOT NULL, phone VARCHAR(12) NOT NULL, street VARCHAR(100) NOT NULL, postal_code VARCHAR(6) NOT NULL, city VARCHAR(60) NOT NULL, is_default BOOLEAN NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, checked_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX customer_address_customer_idx ON customer_address (customer_id, created_at)');
        $this->addSql('CREATE INDEX customer_address_checked_idx ON customer_address (checked_at, customer_id)');
        $this->addSql('CREATE UNIQUE INDEX customer_address_default_key ON customer_address (customer_id) WHERE is_default');

        $this->addSql("ALTER TABLE delivery_method ADD kind VARCHAR(20) DEFAULT 'courier' NOT NULL");
        $this->addSql("ALTER TABLE delivery_method ADD CONSTRAINT delivery_method_kind_check CHECK (kind IN ('courier', 'pickup_point'))");

        $this->addSql('CREATE TABLE delivery_pickup_point (id UUID NOT NULL, code VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL, street VARCHAR(100) NOT NULL, postal_code VARCHAR(6) NOT NULL, city VARCHAR(60) NOT NULL, opening_hours VARCHAR(100) NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX delivery_pickup_point_code_key ON delivery_pickup_point (code)');

        // Only the catalogue of the table changes: an order to a pickup point has no street, postal code nor city.
        $this->addSql('ALTER TABLE ordering_order ALTER street DROP NOT NULL');
        $this->addSql('ALTER TABLE ordering_order ALTER postal_code DROP NOT NULL');
        $this->addSql('ALTER TABLE ordering_order ALTER city DROP NOT NULL');
        $this->addSql('ALTER TABLE ordering_order ADD pickup_point JSONB DEFAULT NULL');
        // NOT VALID: checked for new and changed rows from now on, without scanning the large table under the lock of
        // this migration; Version20261211170100ValidateOrderPickupPointCheck validates it (apps/api/CLAUDE.md). Either
        // the whole address or a pickup point (D9).
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_destination_check CHECK (CASE WHEN pickup_point IS NULL THEN street IS NOT NULL AND postal_code IS NOT NULL AND city IS NOT NULL ELSE street IS NULL AND postal_code IS NULL AND city IS NULL AND jsonb_typeof(pickup_point) = 'object' END) NOT VALID");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_destination_check');
        $this->addSql('ALTER TABLE ordering_order DROP pickup_point');
        $this->addSql('ALTER TABLE ordering_order ALTER street SET NOT NULL');
        $this->addSql('ALTER TABLE ordering_order ALTER postal_code SET NOT NULL');
        $this->addSql('ALTER TABLE ordering_order ALTER city SET NOT NULL');
        $this->addSql('DROP TABLE delivery_pickup_point');
        $this->addSql('ALTER TABLE delivery_method DROP kind');
        $this->addSql('DROP TABLE customer_address');
    }
}
