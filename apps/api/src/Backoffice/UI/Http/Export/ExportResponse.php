<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use App\Backoffice\Application\Export\ExportJob;
use App\Backoffice\Application\Export\ExportStatus;
use OpenApi\Attributes as OA;

#[OA\Schema(
    description: 'A CSV export job.',
    required: ['id', 'type', 'status', 'staffName', 'filters', 'filterLabels', 'createdAt', 'startedAt', 'finishedAt', 'rows', 'size', 'error', 'expiresAt', 'fileName', 'canManage'],
)]
final readonly class ExportResponse
{
    /**
     * @param list<string> $filterLabels
     */
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(description: 'The grid.', example: 'products')]
        public string $type,
        #[OA\Property(description: 'pending, running, completed, failed or cancelled.', enum: ['pending', 'running', 'completed', 'failed', 'cancelled'])]
        public string $status,
        #[OA\Property(description: 'The staff member who started it.')]
        public string $staffName,
        #[OA\Property(type: 'object', description: 'The filters as they were sent (for a new job with the same filters).', additionalProperties: new OA\AdditionalProperties(type: 'string'))]
        public object $filters,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'), description: 'The filters in Polish, e.g. `Status: Opublikowany`.')]
        public array $filterLabels,
        #[OA\Property(format: 'date-time')]
        public string $createdAt,
        #[OA\Property(format: 'date-time', nullable: true)]
        public ?string $startedAt,
        #[OA\Property(format: 'date-time', nullable: true)]
        public ?string $finishedAt,
        #[OA\Property(description: 'The rows written so far (the progress), without the header.')]
        public int $rows,
        #[OA\Property(description: 'The bytes of the file written so far.')]
        public int $size,
        #[OA\Property(description: 'Why the job failed, in Polish.', nullable: true)]
        public ?string $error,
        #[OA\Property(format: 'date-time', description: 'When the job and its file are removed (a year after the creation).')]
        public string $expiresAt,
        #[OA\Property(description: 'The name the file is downloaded under.', example: 'produkty-2026-12-07-1530.csv')]
        public string $fileName,
        #[OA\Property(description: 'Whether the staff member may change the job (cancel, delete): its author, or anyone with `system.transfers.manage_all`.')]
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
