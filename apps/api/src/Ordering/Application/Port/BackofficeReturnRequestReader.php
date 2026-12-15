<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Application\Query\BackofficeReturnRequestCursor;
use App\Ordering\Application\Query\ReturnRequestSearch;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Shared\Domain\BoundedCount;

/**
 * The list of the return and complaint requests of the panel, by the moment of submission (and the id): the oldest
 * first for the waiting ones (a queue), else the newest first.
 */
interface BackofficeReturnRequestReader
{
    /**
     * @param ReturnRequestSearch|null $search         only the requests of an order, or one of them, by number
     * @param \DateTimeImmutable|null  $submittedUntil only the requests submitted at or before this moment (the start of an
     *                                                 export, E4 of docs/features/csv-transfer/spec.md); null for the list
     * @param string|null              $customerId     only the requests of the orders of this account
     *
     * @return list<ListedReturnRequest>
     */
    public function page(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, ?BackofficeReturnRequestCursor $after, int $limit, ?\DateTimeImmutable $submittedUntil = null, ?ReturnRequestSearch $search = null, ?string $customerId = null): array;

    /**
     * @param \DateTimeImmutable|null $submittedBefore only the requests submitted before this moment (the complaints past the
     *                                                 term of the answer, ComplaintAnswerDeadline)
     * @param string|null             $customerId      only the requests of the orders of this account
     */
    public function count(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, int $limit = 10_000, ?ReturnRequestSearch $search = null, ?\DateTimeImmutable $submittedBefore = null, ?string $customerId = null): BoundedCount;
}
