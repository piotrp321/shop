<?php

declare(strict_types=1);

namespace App\Review\Domain;

use App\Shared\Domain\Event\DomainEvent;

/**
 * The published ratings of a product changed (a review was published or hidden): its document in the search index and
 * its pages in the cache of the store are stale. Written to the outbox in the transaction of the change.
 */
final readonly class ProductRatingChanged implements DomainEvent
{
    public function __construct(public string $productId, public \DateTimeImmutable $occurredAt)
    {
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
