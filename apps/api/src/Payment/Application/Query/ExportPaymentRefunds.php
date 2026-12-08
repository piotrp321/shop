<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

/**
 * A page of the export of the refunds of payments (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): the refunds of
 * one state of the list, in its order, and only those that became required at or before the start of the job.
 */
final readonly class ExportPaymentRefunds
{
    /**
     * @param \DateTimeImmutable        $startedAt the start of the job: refunds required later are not exported
     * @param array<string, mixed>|null $cursor    the cursor of the previous page, as it was returned
     * @param positive-int              $limit
     */
    public function __construct(
        public PaymentRefundState $state,
        public \DateTimeImmutable $startedAt,
        public ?array $cursor,
        public int $limit,
    ) {
    }
}
