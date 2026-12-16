<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The audit trail of the staff (docs/features/audit-log/spec.md): one table for every audited operation of the panel,
 * which also replaces the history of access changes (decision D3; the history is in develop only, never on a server, and
 * the demo data comes again from the seed). Schema only.
 */
final class Version20261216120000CreateAuditEntry extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The audit trail of the staff; drops the history of access changes it replaces.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE backoffice_audit_entry (id UUID NOT NULL, occurred_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, actor_type VARCHAR(8) NOT NULL, actor_id VARCHAR(255) DEFAULT NULL, actor_name VARCHAR(255) NOT NULL, actor_super_admin BOOLEAN NOT NULL, permission VARCHAR(64) DEFAULT NULL, route VARCHAR(128) DEFAULT NULL, client_ip VARCHAR(45) DEFAULT NULL, correlation_id UUID DEFAULT NULL, resource_type VARCHAR(32) NOT NULL, resource_id VARCHAR(255) NOT NULL, resource_label VARCHAR(255) DEFAULT NULL, action VARCHAR(32) NOT NULL, before JSONB DEFAULT NULL, after JSONB DEFAULT NULL, summary JSONB DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX backoffice_audit_entry_time_idx ON backoffice_audit_entry (occurred_at, id)');
        $this->addSql('CREATE INDEX backoffice_audit_entry_resource_idx ON backoffice_audit_entry (resource_type, resource_id, occurred_at, id)');
        $this->addSql('CREATE INDEX backoffice_audit_entry_actor_idx ON backoffice_audit_entry (actor_id, occurred_at, id)');
        $this->addSql('CREATE INDEX backoffice_audit_entry_action_idx ON backoffice_audit_entry (action, occurred_at, id)');
        $this->addSql('DROP TABLE backoffice_access_change');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE backoffice_access_change (id UUID NOT NULL, occurred_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, actor_id VARCHAR(255) NOT NULL, actor_name VARCHAR(255) NOT NULL, subject_type VARCHAR(8) NOT NULL, subject_id VARCHAR(255) NOT NULL, action VARCHAR(32) NOT NULL, before JSONB DEFAULT NULL, after JSONB DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX backoffice_access_change_subject_idx ON backoffice_access_change (subject_type, subject_id, occurred_at, id)');
        $this->addSql('DROP TABLE backoffice_audit_entry');
    }
}
