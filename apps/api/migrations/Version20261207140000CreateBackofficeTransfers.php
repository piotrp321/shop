<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The jobs of the asynchronous CSV exports and the audit of their downloads (docs/features/csv-transfer/spec.md, "Model
 * danych"): new, empty tables, so one transactional migration does.
 */
final class Version20261207140000CreateBackofficeTransfers extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'backoffice_export and backoffice_transfer_audit: the CSV export jobs and the audit of their downloads.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE backoffice_export (id UUID NOT NULL, type VARCHAR(40) NOT NULL, staff_id VARCHAR(255) NOT NULL, staff_name VARCHAR(255) NOT NULL, filters JSONB NOT NULL, filter_labels JSONB NOT NULL, status VARCHAR(20) NOT NULL, file_name VARCHAR(100) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, started_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, finished_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, rows BIGINT DEFAULT 0 NOT NULL, size BIGINT DEFAULT 0 NOT NULL, error TEXT DEFAULT NULL, cursor JSONB DEFAULT NULL, next_batch INT DEFAULT 0 NOT NULL, claim_token UUID DEFAULT NULL, claimed_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, upload_id TEXT DEFAULT NULL, parts JSONB DEFAULT '{}' NOT NULL, PRIMARY KEY (id))");
        $this->addSql('CREATE INDEX backoffice_export_staff_idx ON backoffice_export (staff_id, created_at, id)');
        $this->addSql('CREATE INDEX backoffice_export_created_idx ON backoffice_export (created_at, id)');
        $this->addSql('CREATE INDEX backoffice_export_expires_idx ON backoffice_export (expires_at)');
        $this->addSql('CREATE TABLE backoffice_transfer_audit (id UUID NOT NULL, transfer_id UUID NOT NULL, file VARCHAR(20) NOT NULL, staff_id VARCHAR(255) NOT NULL, staff_name VARCHAR(255) NOT NULL, at TIMESTAMP(0) WITH TIME ZONE NOT NULL, client_ip VARCHAR(45) DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX backoffice_transfer_audit_transfer_idx ON backoffice_transfer_audit (transfer_id, at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE backoffice_transfer_audit');
        $this->addSql('DROP TABLE backoffice_export');
    }
}
