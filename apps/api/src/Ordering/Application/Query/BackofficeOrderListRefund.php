<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The refunds still to make of a listed order: their sum in grosze (in the currency of the order), the nearest due
 * date, and whether it is overdue now (past the due date, computed by the API).
 */
final readonly class BackofficeOrderListRefund
{
    public function __construct(
        public int $amount,
        public \DateTimeImmutable $dueAt,
        public bool $overdue,
    ) {
    }
}
