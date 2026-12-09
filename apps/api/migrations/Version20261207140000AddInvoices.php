<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The documents of the orders (docs/features/invoicing/spec.md, "Dane"): invoices and corrections with their copies,
 * the unique numbering per series and the indexes of the order, the customer, the lists, the NIP and the retention.
 * A new, empty table: no data to keep.
 */
final class Version20261207140000AddInvoices extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The table invoicing_invoice.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE invoicing_invoice (kind VARCHAR(3) NOT NULL, correction_kind VARCHAR(10) DEFAULT NULL, series VARCHAR(12) NOT NULL, sequence BIGINT NOT NULL, number VARCHAR(32) NOT NULL, order_id UUID NOT NULL, order_number VARCHAR(20) NOT NULL, order_placed_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, customer_id VARCHAR(255) DEFAULT NULL, demo BOOLEAN NOT NULL, issued_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, sale_date DATE NOT NULL, paid_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, seller JSONB NOT NULL, buyer JSONB NOT NULL, lines JSONB NOT NULL, rates JSONB NOT NULL, corrected_invoice_id UUID DEFAULT NULL, correction_reason VARCHAR(500) DEFAULT NULL, total_gross BIGINT NOT NULL, total_net BIGINT NOT NULL, total_vat BIGINT NOT NULL, buyer_nip VARCHAR(10) DEFAULT NULL, buyer_email VARCHAR(254) DEFAULT NULL, personal_data_removed BOOLEAN NOT NULL, ksef_status VARCHAR(10) NOT NULL, ksef_reference VARCHAR(64) DEFAULT NULL, ksef_number VARCHAR(64) DEFAULT NULL, ksef_accepted_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, ksef_error VARCHAR(500) DEFAULT NULL, version INT DEFAULT 1 NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX invoicing_invoice_order_idx ON invoicing_invoice (order_id)');
        $this->addSql('CREATE INDEX invoicing_invoice_customer_order_idx ON invoicing_invoice (customer_id, order_id)');
        $this->addSql('CREATE INDEX invoicing_invoice_issued_at_id_idx ON invoicing_invoice (issued_at, id)');
        $this->addSql('CREATE INDEX invoicing_invoice_total_gross_id_idx ON invoicing_invoice (total_gross, id)');
        $this->addSql('CREATE INDEX invoicing_invoice_buyer_nip_idx ON invoicing_invoice (buyer_nip) WHERE (buyer_nip IS NOT NULL)');
        $this->addSql('CREATE INDEX invoicing_invoice_retention_idx ON invoicing_invoice (order_placed_at, id) WHERE ((NOT demo) AND (NOT personal_data_removed))');
        $this->addSql('CREATE UNIQUE INDEX invoicing_invoice_series_sequence_key ON invoicing_invoice (series, sequence)');
        $this->addSql('CREATE UNIQUE INDEX invoicing_invoice_number_key ON invoicing_invoice (number)');
        $this->addSql("CREATE UNIQUE INDEX invoicing_invoice_one_invoice_key ON invoicing_invoice (order_id) WHERE ((kind)::text = 'VAT'::text)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE invoicing_invoice');
    }
}
