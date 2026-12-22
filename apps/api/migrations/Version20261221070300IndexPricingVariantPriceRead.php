<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The covering index of the price read by variant (the offers of the store): the read needs no heap row of the table.
 *
 * Built CONCURRENTLY, so writes go on while a large table is indexed. That cannot run in a transaction, so the
 * migration is not transactional and every statement commits. A build that failed (or whose Job was stopped) leaves an
 * INVALID index of its name, which IF NOT EXISTS would keep for good: that one is dropped first, so a retried Job
 * `migrate` builds it anew. A valid index is left as it is.
 */
final class Version20261221070300IndexPricingVariantPriceRead extends AbstractMigration
{
    private const string INDEX = 'pricing_variant_price_read_idx';

    public function getDescription(): string
    {
        return 'Covering index pricing_variant_price_read_idx of pricing_variant_price, built concurrently.';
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
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON pricing_variant_price (variant_id) INCLUDE (currency, gross_amount, net_amount, vat_amount, vat_rate_bp, tax_class, version, updated_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
}
