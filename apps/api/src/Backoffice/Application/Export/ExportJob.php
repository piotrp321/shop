<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * An export job as the panel sees it (E8).
 */
final readonly class ExportJob
{
    /**
     * @param array<string, string> $filters      the filters of the grid, as sent
     * @param list<string>          $filterLabels the filters in Polish, as the tab shows them
     */
    public function __construct(
        public string $id,
        public string $type,
        public string $staffId,
        public string $staffName,
        public array $filters,
        public array $filterLabels,
        public ExportStatus $status,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $finishedAt,
        public int $rows,
        public int $size,
        public ?string $error,
        public \DateTimeImmutable $expiresAt,
        public string $fileName,
    ) {
    }
}
