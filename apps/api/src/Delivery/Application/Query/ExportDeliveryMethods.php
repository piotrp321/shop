<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

/**
 * A page of the export of the delivery methods (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): every method, as
 * the list has no filters, created at or before the start of the job.
 */
final readonly class ExportDeliveryMethods
{
    /**
     * @param \DateTimeImmutable        $startedAt the start of the job: later methods are not exported
     * @param array<string, mixed>|null $cursor    the cursor of the previous page, as it was returned
     * @param positive-int              $limit
     */
    public function __construct(
        public \DateTimeImmutable $startedAt,
        public ?array $cursor,
        public int $limit,
    ) {
    }
}
