<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The marker of the creation of a staff account (docs/features/staff-admin/spec.md, "Zakładanie konta"): written and
 * committed before the account of Keycloak, completed in the transaction that gives its access. No data.
 */
final class Version20261216140000CreateStaffCreation extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The marker of the creation of a staff account: the fingerprint of its request and when it was completed.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE backoffice_staff_creation (staff_id VARCHAR(255) NOT NULL, fingerprint VARCHAR(64) NOT NULL, started_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, completed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, PRIMARY KEY (staff_id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE backoffice_staff_creation');
    }
}
