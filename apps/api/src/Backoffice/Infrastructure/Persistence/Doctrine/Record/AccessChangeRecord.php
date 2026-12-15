<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One change of access (docs/features/staff-rbac/spec.md, "Model"): of a role or of a staff member, written in the
 * transaction of the change. Only defines the schema: DbalStaffAccessStore writes and reads the rows. No foreign key:
 * the history of a removed role stays.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_access_change')]
#[ORM\Index(name: 'backoffice_access_change_subject_idx', columns: ['subject_type', 'subject_id', 'occurred_at', 'id'])]
class AccessChangeRecord
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public readonly string $id,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $occurredAt,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $actorId,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $actorName,
        /** `role` or `staff`. */
        #[ORM\Column(type: Types::STRING, length: 8)]
        public readonly string $subjectType,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $subjectId,
        #[ORM\Column(type: Types::STRING, length: 32)]
        public readonly string $action,
        #[ORM\Column(type: Types::JSONB, nullable: true)]
        public readonly ?array $before,
        #[ORM\Column(type: Types::JSONB, nullable: true)]
        public readonly ?array $after,
    ) {
    }
}
