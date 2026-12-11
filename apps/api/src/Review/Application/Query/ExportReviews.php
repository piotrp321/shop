<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Domain\ReviewStatus;

/**
 * A page of the export of the list of the reviews (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): the status
 * filter of the list and only the reviews first written at or before the start of the job.
 */
final readonly class ExportReviews
{
    /**
     * @param \DateTimeImmutable        $startedAt the start of the job: reviews first written later are not exported
     * @param array<string, mixed>|null $cursor    the cursor of the previous page, as it was returned
     * @param positive-int              $limit
     */
    public function __construct(
        public ?ReviewStatus $status,
        public \DateTimeImmutable $startedAt,
        public ?array $cursor,
        public int $limit,
    ) {
    }
}
