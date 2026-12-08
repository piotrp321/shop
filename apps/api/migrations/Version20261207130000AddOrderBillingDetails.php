<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Other details for the invoice of an order (docs/features/invoicing/spec.md, D2): a nullable JSONB column, so adding
 * it changes only the catalog of the table, without rewriting its rows.
 */
final class Version20261207130000AddOrderBillingDetails extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The billing details of an order.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_order ADD billing_details JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_order DROP billing_details');
    }
}
