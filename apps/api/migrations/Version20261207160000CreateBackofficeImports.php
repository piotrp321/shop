<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The jobs of the CSV imports and their working tables (docs/features/csv-transfer/spec.md, "Model danych"): new,
 * empty tables, so one transactional migration does.
 */
final class Version20261207160000CreateBackofficeImports extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'backoffice_import, backoffice_import_key and backoffice_import_error: the CSV import jobs, the keys of their files and their errors.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE backoffice_import (id UUID NOT NULL, type VARCHAR(40) NOT NULL, staff_id VARCHAR(255) NOT NULL, staff_name VARCHAR(255) NOT NULL, file_name VARCHAR(255) NOT NULL, size BIGINT NOT NULL, status VARCHAR(30) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, phase VARCHAR(20) DEFAULT NULL, upload_id TEXT DEFAULT NULL, header JSONB DEFAULT NULL, data_offset BIGINT DEFAULT 0 NOT NULL, byte_offset BIGINT DEFAULT 0 NOT NULL, row_number BIGINT DEFAULT 1 NOT NULL, next_batch INT DEFAULT 0 NOT NULL, claim_token UUID DEFAULT NULL, claimed_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, rows BIGINT DEFAULT 0 NOT NULL, invalid_rows BIGINT DEFAULT 0 NOT NULL, created BIGINT DEFAULT 0 NOT NULL, changed BIGINT DEFAULT 0 NOT NULL, unchanged BIGINT DEFAULT 0 NOT NULL, applied_rows BIGINT DEFAULT 0 NOT NULL, failed_rows BIGINT DEFAULT 0 NOT NULL, error TEXT DEFAULT NULL, has_report BOOLEAN DEFAULT false NOT NULL, finished_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, approved_by_id VARCHAR(255) DEFAULT NULL, approved_by_name VARCHAR(255) DEFAULT NULL, approved_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, validated_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX backoffice_import_staff_idx ON backoffice_import (staff_id, created_at, id)');
        $this->addSql('CREATE INDEX backoffice_import_created_idx ON backoffice_import (created_at, id)');
        $this->addSql('CREATE INDEX backoffice_import_expires_idx ON backoffice_import (expires_at)');
        $this->addSql('CREATE TABLE backoffice_import_key (import_id UUID NOT NULL, key TEXT NOT NULL, column_name VARCHAR(60) NOT NULL, value TEXT NOT NULL, row BIGINT NOT NULL, first_row BIGINT NOT NULL, rows INT NOT NULL, outcome VARCHAR(20) DEFAULT NULL, duplicate_row BIGINT DEFAULT NULL, PRIMARY KEY (import_id, key))');
        $this->addSql('CREATE TABLE backoffice_import_error (import_id UUID NOT NULL, row BIGINT NOT NULL, column_name VARCHAR(60) NOT NULL, reason TEXT NOT NULL, PRIMARY KEY (import_id, row, column_name))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE backoffice_import_error');
        $this->addSql('DROP TABLE backoffice_import_key');
        $this->addSql('DROP TABLE backoffice_import');
    }
}
