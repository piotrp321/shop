<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A correction to zero and a new invoice give an order a second invoice (docs/features/invoicing/spec.md, D7), so one
 * invoice per order is kept by the lock of the order and the current invoice, not by a unique key. The version of a
 * document is counted by Invoicing (a correction of it), so it has no default of Doctrine's optimistic lock.
 */
final class Version20261207170000InvoicesAfterZeroCorrection extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Invoicing: an order may have a new invoice after a correction to zero';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX invoicing_invoice_one_invoice_key');
        // The version is counted by the documents, no longer by Doctrine.
        $this->addSql('ALTER TABLE invoicing_invoice ALTER version DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoicing_invoice ALTER version SET DEFAULT 1');
        $this->addSql("CREATE UNIQUE INDEX invoicing_invoice_one_invoice_key ON invoicing_invoice (order_id) WHERE ((kind)::text = 'VAT'::text)");
    }
}
