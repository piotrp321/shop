<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A role of the panel (docs/features/staff-rbac/spec.md, "Model"): a named, closed set of permissions. Only defines the
 * schema: DbalStaffAccessStore writes and reads the rows. The migration makes the name unique without regard to case
 * (an index on lower(name)), which the mapping cannot say.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_role')]
class RoleRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public readonly string $id,
        #[ORM\Column(type: Types::STRING, length: 80)]
        public string $name,
        #[ORM\Column(type: Types::STRING, length: 500)]
        public string $description,
        /** @var list<string> the keys of PermissionCatalog */
        #[ORM\Column(type: Types::JSONB)]
        public array $permissions,
        #[ORM\Column(type: Types::INTEGER)]
        public int $version,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $updatedAt,
    ) {
    }
}
