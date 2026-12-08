<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The indexes of the invoice list of the panel (docs/features/invoicing/spec.md, "Indeksy", F14): the filters of kind
 * and of the state in KSeF in the order of the issue, and the documents of a NIP in the same order. The documents of a
 * customer's order are read by the index of the order, so the index by customer goes.
 *
 * The table comes in the same release as this migration (Version20261207140000AddInvoices), empty, so the indexes are
 * built in a transaction and not CONCURRENTLY.
 */
final class Version20261208100000IndexInvoiceList extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Indexes of the invoice list of the panel: by kind, by KSeF state and by NIP, each in the order of the issue.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX invoicing_invoice_customer_order_idx');
        $this->addSql('DROP INDEX invoicing_invoice_buyer_nip_idx');
        $this->addSql('CREATE INDEX invoicing_invoice_buyer_nip_issued_at_id_idx ON invoicing_invoice (buyer_nip, issued_at, id) WHERE (buyer_nip IS NOT NULL)');
        $this->addSql('CREATE INDEX invoicing_invoice_kind_issued_at_id_idx ON invoicing_invoice (kind, issued_at, id)');
        $this->addSql('CREATE INDEX invoicing_invoice_ksef_status_issued_at_id_idx ON invoicing_invoice (ksef_status, issued_at, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX invoicing_invoice_ksef_status_issued_at_id_idx');
        $this->addSql('DROP INDEX invoicing_invoice_kind_issued_at_id_idx');
        $this->addSql('DROP INDEX invoicing_invoice_buyer_nip_issued_at_id_idx');
        $this->addSql('CREATE INDEX invoicing_invoice_buyer_nip_idx ON invoicing_invoice (buyer_nip) WHERE (buyer_nip IS NOT NULL)');
        $this->addSql('CREATE INDEX invoicing_invoice_customer_order_idx ON invoicing_invoice (customer_id, order_id)');
    }
}
