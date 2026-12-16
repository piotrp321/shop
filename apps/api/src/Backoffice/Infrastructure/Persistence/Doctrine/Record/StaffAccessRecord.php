<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The direct permissions of a staff member and the version of their access (the roles and the direct permissions
 * together), which a change compares with the one of its view. Only defines the schema: DbalStaffAccessStore writes and
 * reads the rows. A row exists once the access of the member changed; no copy of the account (name, e-mail, status).
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_staff_access')]
class StaffAccessRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $staffId,
        /** @var list<string> the keys of PermissionCatalog */
        #[ORM\Column(type: Types::JSONB)]
        public array $permissions,
        #[ORM\Column(type: Types::INTEGER)]
        public int $version,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $updatedAt,
    ) {
    }
}
