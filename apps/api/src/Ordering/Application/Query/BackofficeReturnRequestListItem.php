<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

final readonly class BackofficeReturnRequestListItem
{
    public function __construct(
        public string $id,
        public string $number,
        public string $orderId,
        public string $orderNumber,
        public string $kind,
        public ?string $reason,
        public int $pieces,
        public \DateTimeImmutable $submittedAt,
        public string $status,
    ) {
    }
}
