<?php

declare(strict_types=1);

namespace App\Ordering\Application\Event;

use App\Ordering\Domain\OrderReturned as OrderReturnedInOrdering;
use App\Shared\Domain\Event\DomainEvent;

/**
 * Integration event, a public contract of Ordering: a staff member registered a return of an order (its refund is due; an order has any number of returns, each with its id). Published through the outbox with the transaction that
 * changed the order; other modules (Invoicing) and the emails of Ordering subscribe to it and read what they need through
 * the queries of Ordering. A change of its fields reaches every subscriber.
 */
final readonly class OrderReturned implements DomainEvent
{
    public function __construct(public string $orderId, public string $returnId, public \DateTimeImmutable $occurredAt)
    {
    }

    public static function from(OrderReturnedInOrdering $event): self
    {
        return new self($event->orderId, $event->returnId, $event->occurredAt);
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
