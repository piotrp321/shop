<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The sitemap is written as files to Garage by catalog:sitemap:generate (docs/features/seo/spec.md), which needs no
 * published boundaries of the chunks.
 */
final class Version20261204120000DropSitemapCut extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop catalog_sitemap_cut: the sitemap files are generated in one pass over the key of catalog_product.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS catalog_sitemap_cut');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE catalog_sitemap_cut (chunk_size INT NOT NULL, boundaries JSONB NOT NULL, product_count BIGINT NOT NULL, cut_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (chunk_size))');
    }
}
