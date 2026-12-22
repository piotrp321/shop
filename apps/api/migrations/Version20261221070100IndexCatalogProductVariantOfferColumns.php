<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The covering index of the variants of the products of an offers read, in the order of the position: the variants of a product are neighbours in it, while their rows in the heap are not (the ids are random).
 *
 * Built CONCURRENTLY, so writes go on while a large table is indexed. That cannot run in a transaction, so the
 * migration is not transactional and every statement commits. A build that failed (or whose Job was stopped) leaves an
 * INVALID index of its name, which IF NOT EXISTS would keep for good: that one is dropped first, so a retried Job
 * `migrate` builds it anew. A valid index is left as it is.
 */
final class Version20261221070100IndexCatalogProductVariantOfferColumns extends AbstractMigration
{
    private const string INDEX = 'catalog_product_variant_offer_idx';

    public function getDescription(): string
    {
        return 'Covering index catalog_product_variant_offer_idx of catalog_product_variant, built concurrently.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (true === $this->connection->fetchOne('SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?', [self::INDEX])) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON catalog_product_variant (product_id, "position") INCLUDE (id, option_values, sku)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
}
