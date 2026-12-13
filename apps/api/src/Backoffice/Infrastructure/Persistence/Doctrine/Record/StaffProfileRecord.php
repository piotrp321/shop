<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The profile of a staff member: the key of an own avatar (null: the default avatar). Only defines the schema:
 * DbalStaffProfiles writes and reads the rows. A row exists only once the member set an avatar.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_staff_profile')]
class StaffProfileRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $staffId,
        #[ORM\Column(type: Types::STRING, length: 120, nullable: true)]
        public readonly ?string $avatarKey,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $updatedAt,
    ) {
    }
}
