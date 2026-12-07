<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An export job (docs/features/csv-transfer/spec.md, "Model danych"). Only defines the schema: DbalExportJobs reads, locks
 * and writes the rows by DBAL (the lease of a batch is a conditional UPDATE, an exception listed in apps/api/CLAUDE.md).
 * The cursor holds the position of the source and its snapshot (the point in time of the index), the parts the ETags of
 * the uploaded parts by number.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_export')]
#[ORM\Index(name: 'backoffice_export_staff_idx', columns: ['staff_id', 'created_at', 'id'])]
#[ORM\Index(name: 'backoffice_export_created_idx', columns: ['created_at', 'id'])]
#[ORM\Index(name: 'backoffice_export_expires_idx', columns: ['expires_at'])]
class ExportRecord
{
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $rows = '0';

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public string $size = '0';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $error = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public ?array $cursor = null;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $nextBatch = 0;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    public ?string $claimToken = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $claimedUntil = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $uploadId = null;

    /** @var array<string, string> */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '{}'])]
    public array $parts = [];

    /**
     * @param array<string, string> $filters
     * @param list<string>          $filterLabels
     */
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
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        public readonly array $filters,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        public readonly array $filterLabels,
        #[ORM\Column(type: Types::STRING, length: 20)]
        public string $status,
        #[ORM\Column(type: Types::STRING, length: 100)]
        public readonly string $fileName,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $expiresAt,
    ) {
    }
}
