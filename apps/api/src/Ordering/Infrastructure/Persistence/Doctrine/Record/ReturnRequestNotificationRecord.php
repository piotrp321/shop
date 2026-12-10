<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One email of a return or complaint request (`kind`, NotificationKind::RequestReceived or RequestRejected): claimed
 * for sending until `claimed_until`, sent at `sent_at`. Only defines the schema: DbalNotificationLedger
 * (ordering.return_request_notification_ledger) reads and writes the rows by DBAL, never through the request, so its
 * version stays.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ordering_return_request_notification')]
// DBAL requires an index with exactly the foreign key column; the primary key (request_id, kind) does not fulfil it.
#[ORM\Index(name: 'ordering_return_request_notification_request_id_idx', columns: ['request_id'])]
class ReturnRequestNotificationRecord
{
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $claimedUntil = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $sentAt = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: ReturnRequestRecord::class)]
        #[ORM\JoinColumn(name: 'request_id', referencedColumnName: 'id', nullable: false)]
        public readonly ReturnRequestRecord $request,
        #[ORM\Id]
        #[ORM\Column(length: 20)]
        public readonly string $kind,
    ) {
    }
}
