<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

use App\Shared\Domain\Event\DomainEvent;

/**
 * The effective prices of the products of a category subtree changed with a category promotion: a boundary of its
 * period was reached, or the end of an active one moved. One event per promotion, not per product: the subtree may
 * have millions of products, which the consumer refreshes in batches (docs/features/promotions/spec.md, R9).
 */
final readonly class CategoryPromotionPricesChanged implements DomainEvent
{
    public function __construct(
        public string $categoryId,
        public \DateTimeImmutable $occurredAt,
    ) {
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
