<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The outbox of domain events.', required: ['pending', 'capped'])]
final readonly class DashboardOutboxResponse
{
    public function __construct(
        #[OA\Property(description: 'Events waiting to be relayed to the broker, counted up to 1000.', example: 0)]
        public int $pending,
        #[OA\Property(description: 'More than 1000 events: `pending` is 1000.', example: false)]
        public bool $capped,
    ) {
    }
}
