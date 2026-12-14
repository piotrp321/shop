<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\PaymentState;

/**
 * A page of the export of the order list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): the filters of the list,
 * with its rules and messages, and only the orders placed at or before the start of the job.
 */
final readonly class ExportOrders
{
    /**
     * @param BackofficeOrderSort|null  $sort      the sort of the list: its direction when it is by placement, otherwise
     *                                             newest first (the refunds keep their due date)
     * @param \DateTimeImmutable        $startedAt the start of the job: later orders are not exported, and the overdue
     *                                             refunds are those due before it
     * @param array<string, mixed>|null $cursor    the cursor of the previous page, as it was returned
     * @param positive-int              $limit
     */
    public function __construct(
        public ?OrderStatus $status,
        public bool $pendingRefunds,
        public bool $overdueRefunds,
        public ?string $q,
        public ?BackofficeOrderSort $sort,
        public ?string $placedFrom,
        public ?string $placedTo,
        public ?string $customerId,
        public \DateTimeImmutable $startedAt,
        public ?array $cursor,
        public int $limit,
        public ?PaymentState $paymentState = null,
        public ?string $deliveryMethodId = null,
    ) {
    }
}
