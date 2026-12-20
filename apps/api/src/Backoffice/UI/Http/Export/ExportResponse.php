<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use App\Backoffice\Application\Export\ExportJob;
use App\Backoffice\Application\Export\ExportStatus;

final readonly class ExportResponse
{
    /**
     * @param list<string> $filterLabels
     */
    public function __construct(
        public string $id,
        public string $type,
        public string $status,
        public string $staffName,
        public object $filters,
        public array $filterLabels,
        public string $createdAt,
        public ?string $startedAt,
        public ?string $finishedAt,
        public int $rows,
        public int $size,
        public ?string $error,
        public string $expiresAt,
        public string $fileName,
        public bool $canManage,
    ) {
    }

    public static function of(ExportJob $job, bool $canManage): self
    {
        return new self(
            $job->id,
            $job->type,
            $job->status->value,
            $job->staffName,
            (object) $job->filters,
            $job->filterLabels,
            $job->createdAt->format(\DATE_ATOM),
            $job->startedAt?->format(\DATE_ATOM),
            $job->finishedAt?->format(\DATE_ATOM),
            $job->rows,
            $job->size,
            ExportStatus::Failed === $job->status ? $job->error : null,
            $job->expiresAt->format(\DATE_ATOM),
            $job->fileName,
            $canManage,
        );
    }
}
