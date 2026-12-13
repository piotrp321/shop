<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A run of the reindexing chain reindexes a category subtree or the products with a parameter whose filterable state
 * changed (docs/features/search-completeness/spec.md): the run names exactly one of them. A small table of runs, no
 * rewrite of products.
 */
final class Version20261213100000AddParameterReindexRuns extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The reindexing runs of the products with a filterable parameter (catalog_category_reindex.parameter_key).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE catalog_category_reindex ALTER category_id DROP NOT NULL, ADD parameter_key TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE catalog_category_reindex ADD CONSTRAINT catalog_category_reindex_scope CHECK (num_nonnulls(category_id, parameter_key) = 1)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM catalog_category_reindex WHERE category_id IS NULL');
        $this->addSql('ALTER TABLE catalog_category_reindex DROP CONSTRAINT catalog_category_reindex_scope, DROP parameter_key, ALTER category_id SET NOT NULL');
    }
}
