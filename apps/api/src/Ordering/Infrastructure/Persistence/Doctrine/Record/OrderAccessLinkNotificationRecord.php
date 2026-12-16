<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The e-mail with the new link of a guest order after a correction of its address (NotificationKind::AccessLink,
 * docs/features/order-edit/spec.md, E10), once per correction: `correction` is `<order id>/<position>` of the entry in
 * ordering_order_details_change. Only defines the schema: DbalNotificationLedger
 * (ordering.access_link_notification_ledger) reads and writes the rows by DBAL.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ordering_order_access_link_notification')]
class OrderAccessLinkNotificationRecord
{
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $claimedUntil = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $sentAt = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 48)]
        public readonly string $correction,
        #[ORM\Id]
        #[ORM\Column(length: 20)]
        public readonly string $kind,
    ) {
    }
}
