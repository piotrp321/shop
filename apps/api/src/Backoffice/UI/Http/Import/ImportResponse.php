<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use App\Backoffice\Application\Import\ImportJob;
use OpenApi\Attributes as OA;

#[OA\Schema(
    description: 'A CSV import job. The counts of the validation are rows (all, with an error) and, until the approval, what the valid units would do (created, changed, unchanged; a unit is a row, or the rows of one product); the approval sets these three to 0 and the execution counts in them what each applied unit did, next to the rows applied with a change and the rows with an error.',
    required: ['id', 'type', 'status', 'staffName', 'fileName', 'size', 'createdAt', 'finishedAt', 'error', 'progress', 'rows', 'invalidRows', 'created', 'changed', 'unchanged', 'appliedRows', 'failedRows', 'hasReport', 'approvedByName', 'approvedAt', 'expiresAt', 'canManage'],
)]
final readonly class ImportResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(description: 'What the file changes.', example: 'prices')]
        public string $type,
        #[OA\Property(enum: ['pending', 'validating', 'awaiting_approval', 'running', 'completed', 'completed_with_errors', 'failed', 'cancelled'])]
        public string $status,
        #[OA\Property(description: 'The staff member who started it.')]
        public string $staffName,
        #[OA\Property(description: 'The name of the file sent.')]
        public string $fileName,
        #[OA\Property(description: 'The size of the file in bytes.')]
        public int $size,
        #[OA\Property(format: 'date-time')]
        public string $createdAt,
        #[OA\Property(format: 'date-time', nullable: true)]
        public ?string $finishedAt,
        #[OA\Property(description: 'Why the job failed or the file was refused, in Polish.', nullable: true)]
        public ?string $error,
        #[OA\Property(description: 'The part of the file read by the current pass, 0 to 100.', minimum: 0, maximum: 100)]
        public int $progress,
        public int $rows,
        public int $invalidRows,
        public int $created,
        public int $changed,
        public int $unchanged,
        public int $appliedRows,
        public int $failedRows,
        #[OA\Property(description: 'Whether there is a report of errors to download.')]
        public bool $hasReport,
        #[OA\Property(nullable: true)]
        public ?string $approvedByName,
        #[OA\Property(format: 'date-time', nullable: true)]
        public ?string $approvedAt,
        #[OA\Property(format: 'date-time', description: 'When the job and its files are removed (a year after the creation).')]
        public string $expiresAt,
        #[OA\Property(description: 'Whether the staff member may change the job (send its file, approve, cancel, delete): its author, or anyone with `system.transfers.manage_all`.')]
        public bool $canManage,
    ) {
    }

    public static function of(ImportJob $job, bool $canManage): self
    {
        return new self(
            $job->id,
            $job->type,
            $job->status->value,
            $job->staffName,
            $job->fileName,
            $job->size,
            $job->createdAt->format(\DATE_ATOM),
            $job->finishedAt?->format(\DATE_ATOM),
            $job->error,
            $job->progress,
            $job->rows,
            $job->invalidRows,
            $job->created,
            $job->changed,
            $job->unchanged,
            $job->appliedRows,
            $job->failedRows,
            $job->hasReport,
            $job->approvedByName,
            $job->approvedAt?->format(\DATE_ATOM),
            $job->expiresAt->format(\DATE_ATOM),
            $canManage,
        );
    }
}
