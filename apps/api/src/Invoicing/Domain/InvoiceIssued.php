<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

use App\Shared\Domain\Event\DomainEvent;

/**
 * A document (invoice or correction) was issued. Written to the outbox in the transaction that numbered and stored
 * it; the point a future integration with accounting would subscribe to (D13).
 */
final readonly class InvoiceIssued implements DomainEvent
{
    public function __construct(public string $invoiceId, public string $orderId, public \DateTimeImmutable $occurredAt)
    {
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
