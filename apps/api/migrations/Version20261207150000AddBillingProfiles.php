<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The remembered billing details of the customers (docs/features/invoicing/spec.md, "Dane", F4), one row per `sub`.
 * A new, empty table: no data to keep.
 */
final class Version20261207150000AddBillingProfiles extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The table invoicing_billing_profile.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE invoicing_billing_profile (type VARCHAR(7) DEFAULT NULL, name VARCHAR(200) DEFAULT NULL, nip VARCHAR(10) DEFAULT NULL, street VARCHAR(100) DEFAULT NULL, postal_code VARCHAR(6) DEFAULT NULL, city VARCHAR(60) DEFAULT NULL, customer_id VARCHAR(255) NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, checked_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (customer_id))');
        $this->addSql('CREATE INDEX invoicing_billing_profile_check_idx ON invoicing_billing_profile (checked_at, customer_id) WHERE (type IS NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE invoicing_billing_profile');
    }
}
