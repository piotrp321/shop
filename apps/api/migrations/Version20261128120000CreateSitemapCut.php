<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The published version of the sitemap boundaries (docs/features/admin-queries/spec.md, "Granice mapy strony"): a new,
 * empty table, so one transactional migration does. One row per chunk size, replaced by a single INSERT … ON CONFLICT DO
 * UPDATE; the Job `migrate` of the deployment runs catalog:sitemap:cut after the migrations, before the new API starts.
 */
final class Version20261128120000CreateSitemapCut extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'catalog_sitemap_cut: the published version of the sitemap chunk boundaries, one row per chunk size.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE catalog_sitemap_cut (chunk_size INT NOT NULL, boundaries JSONB NOT NULL, product_count BIGINT NOT NULL, cut_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (chunk_size))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE catalog_sitemap_cut');
    }
}
