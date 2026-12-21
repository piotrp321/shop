<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The covering index of the reads of the offers: the variant axes, the tax class, the status and the main category of a product, read by id without the wide heap of catalog_product (13 GB at 10 million products; the index holds about 1 GB).
 *
 * Built CONCURRENTLY, so writes go on while a large table is indexed. That cannot run in a transaction, so the
 * migration is not transactional and every statement commits. A build that failed (or whose Job was stopped) leaves an
 * INVALID index of its name, which IF NOT EXISTS would keep for good: that one is dropped first, so a retried Job
 * `migrate` builds it anew. A valid index is left as it is.
 */
final class Version20261221070000IndexCatalogProductOfferColumns extends AbstractMigration
{
    private const string INDEX = 'catalog_product_offer_idx';

    public function getDescription(): string
    {
        return 'Covering index catalog_product_offer_idx of catalog_product, built concurrently.';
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
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON catalog_product (id) INCLUDE (primary_category_id, variant_axes, tax_class, status)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
}
