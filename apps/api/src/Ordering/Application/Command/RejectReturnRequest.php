<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

/**
 * A staff member rejects a request they saw at expectedVersion with a reason the customer reads.
 */
final readonly class RejectReturnRequest
{
    public function __construct(
        public string $requestId,
        public int $expectedVersion,
        public ?string $reason,
        public string $staffId,
        public string $staffUsername,
    ) {
    }
}
