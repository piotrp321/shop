<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;

/**
 * A page of the return and complaint requests of the panel, of a status, a kind, a number or an account, or of all.
 */
final readonly class ListBackofficeReturnRequests
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE = 100;

    public function __construct(
        public ?ReturnRequestStatus $status,
        public ?ReturnRequestKind $kind,
        public ?string $after,
        public int $perPage,
        public ?ReturnRequestSearch $search = null,
        public ?string $customerId = null,
    ) {
    }
}
