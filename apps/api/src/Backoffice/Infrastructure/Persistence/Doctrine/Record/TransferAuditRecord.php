<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An issue of a download address of a transfer's file (S5). Only defines the schema: DbalExportJobs writes and reads the
 * rows. No foreign key: the transfer may be an export or (later) an import; the removal of a job removes its rows.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_transfer_audit')]
#[ORM\Index(name: 'backoffice_transfer_audit_transfer_idx', columns: ['transfer_id', 'at'])]
class TransferAuditRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public readonly string $id,
        #[ORM\Column(type: Types::GUID)]
        public readonly string $transferId,
        #[ORM\Column(type: Types::STRING, length: 20)]
        public readonly string $file,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $staffId,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $staffName,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $at,
        #[ORM\Column(type: Types::STRING, length: 45, nullable: true)]
        public readonly ?string $clientIp,
    ) {
    }
}
