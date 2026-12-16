<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;

/**
 * A page of the export of the list of the return and complaint requests (docs/features/csv-transfer/spec.md, "Gridy
 * i kolumny"): the filters of the list and only the requests submitted at or before the start of the job.
 */
final readonly class ExportReturnRequests
{
    /**
     * @param \DateTimeImmutable        $startedAt the start of the job: requests submitted later are not exported
     * @param array<string, mixed>|null $cursor    the cursor of the previous page, as it was returned
     * @param positive-int              $limit
     */
    public function __construct(
        public ?ReturnRequestStatus $status,
        public ?ReturnRequestKind $kind,
        public \DateTimeImmutable $startedAt,
        public ?array $cursor,
        public int $limit,
        public ?ReturnRequestSearch $search = null,
        public ?string $customerId = null,
    ) {
    }
}
