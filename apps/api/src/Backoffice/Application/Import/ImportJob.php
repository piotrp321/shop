<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

/**
 * An import job as the panel sees it (I2, I3, I15). The counts of the validation are rows (all, with an error) and,
 * until the approval, units by what they would do (created, changed, unchanged; a unit is a row, or the rows of one
 * product); from the approval these three count what the execution's writes did (I11), next to the rows applied with
 * a change and the rows with an error.
 */
final readonly class ImportJob
{
    public function __construct(
        public string $id,
        public string $type,
        public string $staffId,
        public string $staffName,
        public string $fileName,
        public int $size,
        public ImportStatus $status,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $finishedAt,
        public ?string $error,
        public int $progress,
        public int $rows,
        public int $invalidRows,
        public int $created,
        public int $changed,
        public int $unchanged,
        public int $appliedRows,
        public int $failedRows,
        public bool $hasReport,
        public ?string $approvedByName,
        public ?\DateTimeImmutable $approvedAt,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
