<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A role of a staff member (the `sub` of their account). Only defines the schema: DbalStaffAccessStore writes and reads
 * the rows. The removal of a role removes its assignments; the index of the foreign key serves the members of a role and their count.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_staff_role')]
class StaffRoleRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $staffId,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: RoleRecord::class)]
        #[ORM\JoinColumn(name: 'role_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        public readonly RoleRecord $role,
    ) {
    }
}
