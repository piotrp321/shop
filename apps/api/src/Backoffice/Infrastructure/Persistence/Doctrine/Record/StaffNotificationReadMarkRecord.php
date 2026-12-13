<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Where "mark all" of a staff member left their notifications: the snapshot of the marking statement, so a notification
 * is read when its transaction had committed before it, whatever its moment or id. `xactId` is the marking transaction. Only defines the schema: DbalStaffNotifications writes and reads the rows.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_notification_read_mark')]
class StaffNotificationReadMarkRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $staffId,
        #[ORM\Column(type: Types::TEXT)]
        public readonly string $readSnapshot,
        #[ORM\Column(type: Types::BIGINT)]
        public readonly string $xactId,
    ) {
    }
}
