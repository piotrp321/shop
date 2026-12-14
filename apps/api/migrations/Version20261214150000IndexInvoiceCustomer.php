<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The partial index of the documents of the accounts, in the order of the issue: the invoices of a customer in the
 * panel (docs/features/invoicing/spec.md, "Indeksy"). Built CONCURRENTLY, so the issue of documents goes on while a
 * large table is indexed; that cannot run in a transaction. A build that failed (or whose Job was stopped) leaves an
 * INVALID index of its name, which is dropped first, so a retried Job `migrate` builds it anew.
 */
final class Version20261214150000IndexInvoiceCustomer extends AbstractMigration
{
    private const string NAME = 'invoicing_invoice_customer_issued_at_id_idx';

    public function getDescription(): string
    {
        return 'Partial index (customer_id, issued_at, id) of invoicing_invoice, built concurrently.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (true === $this->connection->fetchOne(
            'SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
            [self::NAME],
        )) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::NAME);
        }
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::NAME.' ON invoicing_invoice (customer_id, issued_at, id) WHERE customer_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::NAME);
    }
}
