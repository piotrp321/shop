<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An import job (docs/features/csv-transfer/spec.md, "Model danych"). Only defines the schema: DbalImportJobs reads,
 * locks and writes the rows by DBAL (the lease of a batch and the lock of a unit, an exception listed in
 * apps/api/CLAUDE.md). The position of a phase is the byte of the source after the last read record and its row
 * number; the counts are those of ImportJob.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_import')]
#[ORM\Index(name: 'backoffice_import_staff_idx', columns: ['staff_id', 'created_at', 'id'])]
#[ORM\Index(name: 'backoffice_import_created_idx', columns: ['created_at', 'id'])]
#[ORM\Index(name: 'backoffice_import_expires_idx', columns: ['expires_at'])]
class ImportRecord
{
    #[ORM\Column(type: Types::STRING, length: 20, nullable: true)]
    public ?string $phase = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $uploadId = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public ?array $header = null;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $dataOffset = '0';

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $byteOffset = '0';

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 1])]
    public string $rowNumber = '1';

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $nextBatch = 0;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    public ?string $claimToken = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $claimedUntil = null;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $rows = '0';

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $invalidRows = '0';

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $created = '0';

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $changed = '0';

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $unchanged = '0';

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $appliedRows = '0';

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $failedRows = '0';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $error = null;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $hasReport = false;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    public ?string $approvedById = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    public ?string $approvedByName = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $approvedAt = null;

    /** When the validation ended: the job waits for the approval 7 days from it (I4). */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $validatedAt = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public readonly string $id,
        #[ORM\Column(type: Types::STRING, length: 40)]
        public readonly string $type,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $staffId,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $staffName,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $fileName,
        #[ORM\Column(type: Types::BIGINT)]
        public readonly string $size,
        #[ORM\Column(type: Types::STRING, length: 30)]
        public string $status,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $expiresAt,
    ) {
    }
}
