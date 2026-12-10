<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

/**
 * A staff member marks a pending refund of an order they saw at expectedVersion as transferred, with an optional
 * note: the one of the return returnId, or without it the one of the cancellation.
 */
final readonly class CompleteRefund
{
    public function __construct(
        public string $orderId,
        public int $expectedVersion,
        public ?string $note,
        public string $staffId,
        public string $staffUsername,
        public ?string $returnId = null,
    ) {
    }
}
