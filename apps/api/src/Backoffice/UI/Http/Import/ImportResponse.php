<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use App\Backoffice\Application\Import\ImportJob;

final readonly class ImportResponse
{
    public function __construct(
        public string $id,
        public string $type,
        public string $status,
        public string $staffName,
        public string $fileName,
        public int $size,
        public string $createdAt,
        public ?string $finishedAt,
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
        public ?string $approvedAt,
        public string $expiresAt,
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
