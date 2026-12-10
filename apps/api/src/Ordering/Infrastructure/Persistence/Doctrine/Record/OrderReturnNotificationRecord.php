<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One email of a return of an order (`kind`, NotificationKind::ReturnReceived): claimed for sending until
 * `claimed_until`, sent at `sent_at`. Only defines the schema: DbalNotificationLedger
 * (ordering.return_notification_ledger) reads and writes the rows by DBAL, never through the order, so its version
 * stays.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ordering_order_return_notification')]
// DBAL requires an index with exactly the foreign key column; the primary key (return_id, kind) does not fulfil it.
#[ORM\Index(name: 'ordering_order_return_notification_return_id_idx', columns: ['return_id'])]
class OrderReturnNotificationRecord
{
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $claimedUntil = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $sentAt = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: OrderReturnRecord::class)]
        #[ORM\JoinColumn(name: 'return_id', referencedColumnName: 'id', nullable: false)]
        public readonly OrderReturnRecord $orderReturn,
        #[ORM\Id]
        #[ORM\Column(length: 20)]
        public readonly string $kind,
    ) {
    }
}
