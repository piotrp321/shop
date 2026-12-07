<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The email of a document (`kind` issued, SendInvoice): claimed for sending until `claimed_until`, sent at `sent_at`.
 * Only defines the schema: DbalNotificationLedger (invoicing.notification_ledger) reads and writes the rows by DBAL.
 * The migration adds the CHECK constraints of the kind and of a sent email without a claim.
 */
#[ORM\Entity]
#[ORM\Table(name: 'invoicing_invoice_notification')]
// DBAL requires an index with exactly the foreign key column; the primary key (invoice_id, kind) does not fulfil it.
#[ORM\Index(name: 'invoicing_invoice_notification_invoice_id_idx', columns: ['invoice_id'])]
class InvoiceNotificationRecord
{
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $claimedUntil = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $sentAt = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: InvoiceRecord::class)]
        #[ORM\JoinColumn(name: 'invoice_id', referencedColumnName: 'id', nullable: false)]
        public readonly InvoiceRecord $invoice,
        #[ORM\Id]
        #[ORM\Column(length: 20)]
        public readonly string $kind,
    ) {
    }
}
