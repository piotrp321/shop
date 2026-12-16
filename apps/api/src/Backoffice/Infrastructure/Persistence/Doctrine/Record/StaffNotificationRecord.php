<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A panel notification: an occurrence of an event about a subject, for one staff member (`recipientStaffId`) or for
 * every member the voter of its type lets in (null). One row per occurrence: the unique (type, subject, moment) keeps
 * a repeated write from adding it twice. `xactId` is the id of the transaction that wrote it: whether a read mark
 * covers it is decided by the commit, not by the moment or the order of the ids. Only defines the schema: DbalStaffNotifications writes and reads the rows.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_notification')]
#[ORM\UniqueConstraint(name: 'backoffice_notification_occurrence_uniq', columns: ['type', 'subject_id', 'occurred_at'])]
#[ORM\Index(name: 'backoffice_notification_occurred_idx', columns: ['occurred_at', 'id'])]
#[ORM\Index(name: 'backoffice_notification_recipient_idx', columns: ['recipient_staff_id', 'xact_id'], options: ['where' => '(recipient_staff_id IS NOT NULL)'])]
#[ORM\Index(name: 'backoffice_notification_group_idx', columns: ['type', 'xact_id'], options: ['where' => '(recipient_staff_id IS NULL)'])]
class StaffNotificationRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public readonly string $id,
        #[ORM\Column(type: Types::STRING, length: 40)]
        public readonly string $type,
        #[ORM\Column(type: Types::GUID)]
        public readonly string $subjectId,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, precision: 6)]
        public readonly \DateTimeImmutable $occurredAt,
        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        public readonly ?string $recipientStaffId,
        #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
        public readonly ?string $label,
        #[ORM\Column(type: Types::BIGINT)]
        public readonly string $xactId,
    ) {
    }
}
