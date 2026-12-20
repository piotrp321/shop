<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\CatalogCategories;
use App\Pricing\Application\Port\Clock;
use App\Pricing\Application\Port\OmnibusHistory;
use App\Pricing\Domain\Price\ProductId;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\LowestPriorPrice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetCurrentPricesHandler
{
    public function __construct(
        private CurrentEffectivePrices $effectivePrices,
        private OmnibusHistory $omnibus,
        private Clock $clock,
        private CatalogCategories $categories,
    ) {
    }

    /**
     * The effective prices by CurrentEffectivePrices (one read for the prices, one for the active promotions); with
     * the flag and a variant in a promotion, one read each of the history and the earlier promotions. A variant
     * without an effective price (no catalog price, or one at a rate that is no longer the rate of its class, see
     * EffectivePrice) has no snapshot: it cannot be bought until the price is repaired. The snapshots follow the
     * order of the request, a repeated id answers once.
     *
     * @return list<PriceSnapshot>
     *
     * @throws InvalidCurrentPricesQuery
     */
    public function __invoke(GetCurrentPrices $query): array
    {
        $count = \count($query->variantIds);
        if ($count < 1 || $count > GetCurrentPrices::MAX_VARIANTS) {
            throw InvalidCurrentPricesQuery::variantCountOutOfRange();
        }

        $ids = [];
        foreach ($query->variantIds as $raw) {
            try {
                $id = VariantId::fromString($raw);
            } catch (\InvalidArgumentException) {
                throw InvalidCurrentPricesQuery::notAVariantId();
            }
            $ids[$id->toString()] = $id;
        }
        $products = $this->productsOf($query->productIds, $ids);

        $now = $this->clock->now();
        $current = $this->effectivePrices->at(array_values($ids), $now, $products);
        $lowestPrior = $query->withLowestPriorPrice ? $this->lowestPriorPrices($current, $now, $products) : [];

        $snapshots = [];
        foreach ($current as $key => $price) {
            $promotion = $price->promotion;
            $breakdown = $price->effective->breakdown();
            $omnibus = $lowestPrior[$key] ?? null;
            $snapshots[] = new PriceSnapshot(
                $key,
                $price->catalog->taxClass()->toString(),
                $breakdown->rate()->basisPoints(),
                $breakdown->net()->amount(),
                $breakdown->vat()->amount(),
                $breakdown->gross()->amount(),
                $breakdown->currency()->value,
                $price->catalog->version(),
                $price->effective->regularGross()->amount(),
                null === $promotion ? null : new PricePromotion(
                    $promotion->promotion->id->toString(),
                    $promotion->name,
                    $promotion->promotion->benefit->kind()->value,
                    $promotion->promotion->benefit->value(),
                    $promotion->period->endsAt(),
                    $omnibus,
                    null !== $omnibus && $breakdown->gross()->amount() < $omnibus,
                ),
            );
        }

        return $snapshots;
    }

    /**
     * The product of each requested variant, from the map of the query; empty when the map misses one, so that the
     * reads fall back to the variants.
     *
     * @param array<string, string>    $raw by variant UUID
     * @param array<string, VariantId> $ids
     *
     * @return array<string, ProductId> by variant id
     *
     * @throws InvalidCurrentPricesQuery
     */
    private function productsOf(array $raw, array $ids): array
    {
        if (\count($raw) > GetCurrentPrices::MAX_VARIANTS) {
            throw InvalidCurrentPricesQuery::variantCountOutOfRange();
        }
        $products = [];
        foreach ($raw as $variantId => $productId) {
            try {
                $variant = VariantId::fromString((string) $variantId);
            } catch (\InvalidArgumentException) {
                throw InvalidCurrentPricesQuery::notAVariantId();
            }
            try {
                $products[$variant->toString()] = ProductId::fromString($productId);
            } catch (\InvalidArgumentException) {
                throw InvalidCurrentPricesQuery::notAProductId();
            }
        }

        return [] === array_diff_key($ids, $products) ? $products : [];
    }

    /**
     * The Omnibus prices of the variants in a promotion: one read of the history and one of the promotions since the
     * horizon, and only when a promotion of a category is among them, the products of the variants (from $products
     * when the caller gave them, else read from Catalog) and the journal of their categories since then (R7). A
     * variant whose stretch of the current price, or its window, reaches back before the horizon (overlapping
     * promotions) is read again from an earlier one, alone with the others like it.
     *
     * @param array<string, CurrentEffectivePrice> $current  by variant id
     * @param array<string, ProductId>             $products by variant id, every requested variant or none
     *
     * @return array<string, int|null> the Omnibus gross by variant id
     */
    private function lowestPriorPrices(array $current, \DateTimeImmutable $now, array $products): array
    {
        $pending = array_filter($current, static fn (CurrentEffectivePrice $price): bool => null !== $price->promotion);
        $lowest = [];
        for ($since = LowestPriorPrice::horizon($now); [] !== $pending; $since = LowestPriorPrice::earlier($since, $now)) {
            $variantIds = array_values(array_map(static fn (CurrentEffectivePrice $price): VariantId => $price->catalog->id(), $pending));
            $history = $this->omnibus->prices($variantIds, $since);
            [$ofVariants, $ofCategories] = $this->omnibus->promotions($variantIds, $since);

            $productOf = [];
            $membership = null;
            if ([] !== $ofCategories) {
                if ([] !== $products) {
                    foreach ($variantIds as $variantId) {
                        $productOf[$variantId->toString()] = $products[$variantId->toString()]->toString();
                    }
                } else {
                    foreach ($this->categories->ofVariants($variantIds) as $variantId => $variant) {
                        $productOf[$variantId] = $variant['productId'];
                    }
                }
                $membership = $this->categories->membershipSince(array_values(array_unique($productOf)), $since);
            }

            foreach ($pending as $variantId => $price) {
                $omnibus = LowestPriorPrice::of(
                    $now,
                    $price->effective->breakdown()->gross(),
                    $history[$variantId] ?? [],
                    [...$ofVariants[$variantId] ?? [], ...$ofCategories],
                    $membership,
                    $productOf[$variantId] ?? '',
                    $since,
                );
                if (false !== $omnibus) {
                    $lowest[$variantId] = $omnibus?->amount();
                    unset($pending[$variantId]);
                }
            }
        }

        return $lowest;
    }
}
