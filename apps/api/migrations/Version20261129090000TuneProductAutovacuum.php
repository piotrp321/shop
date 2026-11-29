<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The autovacuum of catalog_product after 1% of its rows instead of the default 20% (docs/features/runtime-config/spec.md, "Postgres"):
 * on the server, after the generator, the table never reached the default threshold, its visibility map fell to 75% and the index-only
 * scans of the panel read the heap (85-118 s instead of 1.3 s after a VACUUM). Only the storage parameters change: no rewrite, a short
 * SHARE UPDATE EXCLUSIVE lock.
 */
final class Version20261129090000TuneProductAutovacuum extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'catalog_product: autovacuum and autoanalyze after 1% of the rows change.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE catalog_product SET (autovacuum_vacuum_scale_factor = 0.01, autovacuum_vacuum_insert_scale_factor = 0.01, autovacuum_analyze_scale_factor = 0.01)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE catalog_product RESET (autovacuum_vacuum_scale_factor, autovacuum_vacuum_insert_scale_factor, autovacuum_analyze_scale_factor)');
    }
}
