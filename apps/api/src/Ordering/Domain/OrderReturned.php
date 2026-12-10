<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Event\DomainEvent;

/**
 * A staff member registered a return of a shipped or delivered order (its refund is due); an order has any number of
 * returns. Written to the outbox in the transaction that registered it.
 */
final readonly class OrderReturned implements DomainEvent
{
    public function __construct(public string $orderId, public string $returnId, public \DateTimeImmutable $occurredAt)
    {
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
