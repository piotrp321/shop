<?php

declare(strict_types=1);

namespace App\Pricing\Application\Command;

use App\Pricing\Application\Port\VariantSummaries;
use App\Pricing\Domain\Promotion\CategoryPromotionPricesChanged;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionPriceChangeSource;
use App\Pricing\Domain\Promotion\PromotionPricesChanged;
use App\Pricing\Domain\Promotion\PromotionType;
use App\Shared\Domain\Event\DomainEventPublisher;

/**
 * Publishes PromotionPricesChanged once per product of the variants of a promotion, in the order of its variants: a
 * product with 20 variants in the promotion is one reindex and one invalidation. The products come from Catalog
 * (VariantSummaries, in batches of its limit); a variant Catalog does not know (deleted, or of a draft) has no page
 * and no document in the store to refresh, so it is skipped. A category promotion publishes one
 * CategoryPromotionPricesChanged for its subtree instead (R9); a cart promotion changes no price of a product.
 */
final readonly class PromotionPriceEvents
{
    public function __construct(
        private VariantSummaries $variants,
        private DomainEventPublisher $events,
    ) {
    }

    public function publishFor(Promotion $promotion, \DateTimeImmutable $now): void
    {
        if (PromotionType::Cart === $promotion->type()) {
            // A cart discount changes no price of a product.
            return;
        }
        $categoryId = $promotion->categoryId();
        if (null !== $categoryId) {
            $this->events->publish(new CategoryPromotionPricesChanged($categoryId->toString(), $now));

            return;
        }

        $summaries = $this->variants->of($promotion->variantIds());
        $products = [];
        foreach ($promotion->variantIds() as $variantId) {
            $summary = $summaries[$variantId->toString()] ?? null;
            if (null !== $summary) {
                $products[$summary->productId] = true;
            }
        }

        $this->events->publish(...array_map(
            static fn (string $productId): PromotionPricesChanged => new PromotionPricesChanged($productId, PromotionPriceChangeSource::Promotion, $now),
            array_keys($products),
        ));
    }
}
