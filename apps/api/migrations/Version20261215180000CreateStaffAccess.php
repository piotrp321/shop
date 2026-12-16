<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The roles and the access of the staff members (docs/features/staff-rbac/spec.md, "Model"): the roles, the roles of a
 * staff member, their direct permissions with the version of their access, and the history of the changes. The name of
 * a role is unique without regard to case through an index on lower(name), which the mapping cannot say. No data: the
 * default roles and the assignments come from the seed and the generator.
 */
final class Version20261215180000CreateStaffAccess extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Roles, role assignments, direct permissions and the history of access changes of the staff.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE backoffice_role (id UUID NOT NULL, name VARCHAR(80) NOT NULL, description VARCHAR(500) NOT NULL, permissions JSONB NOT NULL, version INT NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX backoffice_role_name_key ON backoffice_role (lower(name))');
        $this->addSql('CREATE TABLE backoffice_staff_role (staff_id VARCHAR(255) NOT NULL, role_id UUID NOT NULL, PRIMARY KEY (staff_id, role_id))');
        $this->addSql('CREATE INDEX IDX_7DEFB116D60322AC ON backoffice_staff_role (role_id)');
        $this->addSql('ALTER TABLE backoffice_staff_role ADD CONSTRAINT FK_7DEFB116D60322AC FOREIGN KEY (role_id) REFERENCES backoffice_role (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE TABLE backoffice_staff_access (staff_id VARCHAR(255) NOT NULL, permissions JSONB NOT NULL, version INT NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (staff_id))');
        $this->addSql('CREATE TABLE backoffice_access_change (id UUID NOT NULL, occurred_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, actor_id VARCHAR(255) NOT NULL, actor_name VARCHAR(255) NOT NULL, subject_type VARCHAR(8) NOT NULL, subject_id VARCHAR(255) NOT NULL, action VARCHAR(32) NOT NULL, before JSONB DEFAULT NULL, after JSONB DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX backoffice_access_change_subject_idx ON backoffice_access_change (subject_type, subject_id, occurred_at, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE backoffice_access_change');
        $this->addSql('DROP TABLE backoffice_staff_access');
        $this->addSql('DROP TABLE backoffice_staff_role');
        $this->addSql('DROP TABLE backoffice_role');
    }
}
