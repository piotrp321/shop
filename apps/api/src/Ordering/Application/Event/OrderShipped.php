<?php

declare(strict_types=1);

namespace App\Ordering\Application\Event;

use App\Ordering\Domain\OrderShipped as OrderShippedInOrdering;
use App\Shared\Domain\Event\DomainEvent;

/**
 * Integration event, a public contract of Ordering: a staff member shipped an order. Published through the outbox with the transaction that
 * changed the order; other modules (Invoicing) and the emails of Ordering subscribe to it and read what they need through
 * the queries of Ordering. A change of its fields reaches every subscriber.
 */
final readonly class OrderShipped implements DomainEvent
{
    public function __construct(public string $orderId, public \DateTimeImmutable $occurredAt)
    {
    }

    public static function from(OrderShippedInOrdering $event): self
    {
        return new self($event->orderId, $event->occurredAt);
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
