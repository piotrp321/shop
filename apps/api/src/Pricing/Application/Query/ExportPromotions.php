<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Domain\Promotion\PromotionStatus;

/**
 * A page of the export of the promotion list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): the status filter of
 * the list, taken at the start of the job, and only the promotions created at or before it. Answered with a
 * {@see PromotionExportPage}.
 */
final readonly class ExportPromotions
{
    /**
     * @param PromotionStatus|null      $status    only the promotions in this status at the start of the job
     * @param \DateTimeImmutable        $startedAt the start of the job: later promotions are not exported, and the status is
     *                                             the one at this moment
     * @param array<string, mixed>|null $cursor    the cursor of the previous page, as it was returned
     * @param positive-int              $limit
     */
    public function __construct(
        public ?PromotionStatus $status,
        public \DateTimeImmutable $startedAt,
        public ?array $cursor,
        public int $limit,
    ) {
    }
}
