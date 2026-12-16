<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering;

use App\Ordering\Application\Port\BackofficeReturnRequestReader;
use App\Ordering\Application\Query\BackofficeReturnRequestCursor;
use App\Ordering\Application\Query\ReturnRequestSearch;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Shared\Domain\BoundedCount;

/**
 * Counts only: records what it was asked to count and answers with $total.
 */
final class CountingReturnRequestReader implements BackofficeReturnRequestReader
{
    public BoundedCount $total;

    /** @var list<array{?ReturnRequestStatus, ?ReturnRequestKind, int, ?\DateTimeImmutable}> */
    public array $counts = [];

    public function __construct()
    {
        $this->total = new BoundedCount(0, false);
    }

    public function page(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, ?BackofficeReturnRequestCursor $after, int $limit, ?\DateTimeImmutable $submittedUntil = null, ?ReturnRequestSearch $search = null, ?string $customerId = null): array
    {
        throw new \LogicException('Not used by the queues.');
    }

    public function count(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, int $limit = 10_000, ?ReturnRequestSearch $search = null, ?\DateTimeImmutable $submittedBefore = null, ?string $customerId = null): BoundedCount
    {
        $this->counts[] = [$status, $kind, $limit, $submittedBefore];

        return $this->total;
    }
}
