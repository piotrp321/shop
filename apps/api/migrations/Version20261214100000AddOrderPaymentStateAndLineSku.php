<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The payment state of an order (Order::paymentState(), written with every save of the order like the summary of the
 * pending refunds) and the SKU of the variant of an order line, copied at the placement (ORDERS-ADMIN,
 * docs/features/order-management/spec.md). Schema only: the default fills the existing rows without a rewrite of the
 * table and is dropped at once; the demo data gets the real values from the generator.
 */
final class Version20261214100000AddOrderPaymentStateAndLineSku extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Payment state of ordering_order and SKU of ordering_order_line.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE ordering_order ADD payment_state VARCHAR(20) DEFAULT 'paid' NOT NULL");
        $this->addSql('ALTER TABLE ordering_order ALTER payment_state DROP DEFAULT');
        $this->addSql('ALTER TABLE ordering_order_line ADD sku VARCHAR(40) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_order_line DROP sku');
        $this->addSql('ALTER TABLE ordering_order DROP payment_state');
    }
}
