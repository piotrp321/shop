<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

final readonly class BackofficeCustomerSummaryResponse
{
    public function __construct(
        public int $orderCount,
        public int $paidCount,
        public int $paidGross,
        public int $refundedGross,
        public string $currency,
        public string $firstOrderAt,
        public string $lastOrderAt,
    ) {
    }
}
