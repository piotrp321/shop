<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Product;

use App\Shared\Domain\Event\DomainEvent;

/**
 * Recorded by an edit, a publication and an unpublication of a product. Internal to Catalog: the command handler
 * publishes it as the integration event {@see \App\Catalog\Application\Event\ProductChanged}. `slug` is the slug
 * after the change; `leftCategoryIds` are the categories the product left in the unit of work (their listings show it
 * no more, docs/features/frontend-cache/spec.md, F9).
 */
final readonly class ProductChanged implements DomainEvent
{
    /**
     * @param list<string> $leftCategoryIds
     */
    public function __construct(
        public string $productId,
        public string $slug,
        public \DateTimeImmutable $occurredAt,
        public array $leftCategoryIds = [],
    ) {
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
