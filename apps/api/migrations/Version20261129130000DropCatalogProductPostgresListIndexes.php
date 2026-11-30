<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Drops the indexes that only the optimizations of the product list on PostgreSQL read (the bigrams of the name for a
 * phrase without a trigram, and the products of a category in the order of both sorts), which the list does not use
 * any more, and restores the index of catalog_product.primary_category_id that those made redundant (the foreign key
 * check and the counts of the categories read it). The indexes of the list that stay are the ones the statements read:
 * (name, id), (updated_at, id), the partial ones of the drafts and of the products without images, and the trigrams of
 * the name.
 *
 * The index of the category is built first, so no read of a product by its category is ever left without one. Built and
 * dropped CONCURRENTLY, so writes of products go on. That cannot run in a transaction, so the migration is not
 * transactional and every statement commits on its own. A build that failed (or whose Job was stopped) leaves an
 * INVALID index of its name, which IF NOT EXISTS would keep for good: that one is dropped first, so a retried Job
 * `migrate` builds it anew. A valid index is left as it is.
 */
final class Version20261129130000DropCatalogProductPostgresListIndexes extends AbstractMigration
{
    private const string CATEGORY_INDEX = 'catalog_product_primary_category_id_idx';
    private const string BIGRAMS_INDEX = 'catalog_product_name_bigrams_idx';

    // The indexes dropped, with the definitions they were built with (down() builds them again).
    private const array DROPPED = [
        'catalog_product_category_name_id_idx' => '(primary_category_id, name, id)',
        'catalog_product_category_updated_at_id_idx' => '(primary_category_id, updated_at, id)',
        'catalog_product_category_draft_name_id_idx' => "(primary_category_id, name, id) WHERE status = 'draft'",
        'catalog_product_category_draft_updated_at_id_idx' => "(primary_category_id, updated_at, id) WHERE status = 'draft'",
        'catalog_product_category_without_images_name_id_idx' => "(primary_category_id, name, id) WHERE images = '[]'::jsonb",
        'catalog_product_category_without_images_updated_at_id_idx' => "(primary_category_id, updated_at, id) WHERE images = '[]'::jsonb",
    ];

    public function getDescription(): string
    {
        return 'Drops the bigram and by-category indexes of the product list, restores the index of catalog_product.primary_category_id, concurrently.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if ($this->isInvalid(self::CATEGORY_INDEX)) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::CATEGORY_INDEX);
        }
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::CATEGORY_INDEX.' ON catalog_product (primary_category_id)');
        foreach (array_keys(self::DROPPED) as $name) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.$name);
        }
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::BIGRAMS_INDEX);
        $this->addSql('DROP FUNCTION IF EXISTS catalog_name_bigrams(text)');
    }

    public function down(Schema $schema): void
    {
        // The length is taken of the lowered text too: lower() may change the number of characters.
        $this->addSql(
            'CREATE OR REPLACE FUNCTION catalog_name_bigrams(text) RETURNS text[] LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT AS $$'
            .' SELECT coalesce(array_agg(DISTINCT substr(lower($1), i, 2)), \'{}\'::text[])'
            .' FROM generate_series(1, greatest(length(lower($1)) - 1, 0)) AS i $$',
        );
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::BIGRAMS_INDEX.' ON catalog_product USING gin (catalog_name_bigrams(name))');
        foreach (self::DROPPED as $name => $definition) {
            $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.$name.' ON catalog_product '.$definition);
        }
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::CATEGORY_INDEX);
    }

    private function isInvalid(string $name): bool
    {
        return true === $this->connection->fetchOne(
            'SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
            [$name],
        );
    }
}
