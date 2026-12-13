<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A staff member read a notification. Only defines the schema: DbalStaffNotifications writes and reads the rows.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_notification_read')]
class StaffNotificationReadRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: StaffNotificationRecord::class)]
        #[ORM\JoinColumn(name: 'notification_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        public readonly StaffNotificationRecord $notification,
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $staffId,
    ) {
    }
}
