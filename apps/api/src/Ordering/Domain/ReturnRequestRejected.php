<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Event\DomainEvent;

/**
 * A staff member rejected a return or complaint request with a reason (its email to the customer). Written to the outbox in the transaction that stored it.
 */
final readonly class ReturnRequestRejected implements DomainEvent
{
    public function __construct(public string $orderId, public string $requestId, public \DateTimeImmutable $occurredAt)
    {
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
