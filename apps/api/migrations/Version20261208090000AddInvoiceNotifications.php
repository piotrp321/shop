<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208090000AddInvoiceNotifications extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the notifications of documents: the sending lease and the moment the email of a document went out.';
    }

    public function up(Schema $schema): void
    {
        // The shape of ordering_order_notification (DbalNotificationLedger works on both). The CHECK constraints keep
        // the known kind and a sent email without a claim; the rows go with their document only in the demo reset.
        $this->addSql("CREATE TABLE invoicing_invoice_notification (invoice_id UUID NOT NULL, kind VARCHAR(20) NOT NULL, claimed_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, sent_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, PRIMARY KEY (invoice_id, kind), CONSTRAINT invoicing_invoice_notification_kind_check CHECK (kind IN ('issued')), CONSTRAINT invoicing_invoice_notification_sent_check CHECK (sent_at IS NULL OR claimed_until IS NULL))");
        $this->addSql('CREATE INDEX invoicing_invoice_notification_invoice_id_idx ON invoicing_invoice_notification (invoice_id)');
        $this->addSql('ALTER TABLE invoicing_invoice_notification ADD CONSTRAINT invoicing_invoice_notification_invoice_fk FOREIGN KEY (invoice_id) REFERENCES invoicing_invoice (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE invoicing_invoice_notification');
    }
}
