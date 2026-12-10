<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * A request as a row of the list of the panel.
 */
final readonly class ListedReturnRequest
{
    public function __construct(
        public string $id,
        public string $orderId,
        public string $orderNumber,
        public int $sequence,
        public string $kind,
        public ?string $reason,
        public string $status,
        public \DateTimeImmutable $submittedAt,
        /** The requested pieces of all its lines. */
        public int $pieces,
        /** When the request was decided, null while it waits. */
        public ?\DateTimeImmutable $decidedAt = null,
    ) {
    }
}
