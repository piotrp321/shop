<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The marker of the creation of a staff account through the panel: the fingerprint of the request that started it
 * (committed before the account of Keycloak) and when it was completed (with the access, in one transaction). Only
 * defines the schema: DbalStaffAccessStore writes and reads the rows. No copy of the account (D1).
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_staff_creation')]
class StaffCreationRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $staffId,
        /** The SHA-256 of the request in hex (CreateStaffAccount::fingerprint()). */
        #[ORM\Column(type: Types::STRING, length: 64)]
        public string $fingerprint,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $startedAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        public ?\DateTimeImmutable $completedAt = null,
    ) {
    }
}
