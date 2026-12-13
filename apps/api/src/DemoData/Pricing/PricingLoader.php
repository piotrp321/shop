<?php

declare(strict_types=1);

namespace App\DemoData\Pricing;

use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Copy\CopyWriter;
use App\DemoData\Profile\RunContext;
use Doctrine\DBAL\Connection;

/**
 * The pricing rows of the generator: the price and the price history of every generated variant (written by the products
 * step, which computes them with the product: CatalogLoader), the ended promotions and the historical discount codes
 * (the promotions step), written with COPY (no aggregates, no events, no outbox: the search index and the caches are
 * refreshed by the end of bin/generate-demo). The rows are the ones the application leaves: a variant has its current
 * price (version 1, 2 after a change) and the history entries, a promotion keeps its period, benefit, scope (the
 * variants, or a category without variant rows) or minimum of the order and combination flags (its status is never
 * stored, and an ended promotion leaves no history entry), a code its terms and combination flags.
 *
 * Tables written: pricing_variant_price, pricing_price_history, pricing_promotion, pricing_promotion_variant,
 * pricing_discount_code.
 */
final readonly class PricingLoader
{
    public function __construct(
        private Connection $connection,
        private CopyWriter $copy,
        private Dictionaries $dictionaries,
    ) {
    }

    /**
     * Writes the current prices and the history entries of the variants of one part of the products, in the transaction of
     * the caller.
     *
     * @param array<string, PriceTimeline> $timelines by the id of the variant
     *
     * @return array{int, int} the variants and the history entries written
     */
    public function writePrices(array $timelines): array
    {
        $this->copy->copy(
            'pricing_variant_price',
            ['variant_id', 'currency', 'gross_amount', 'net_amount', 'vat_amount', 'vat_rate_bp', 'tax_class', 'version', 'updated_at'],
            $this->priceRows($timelines),
        );
        $entries = $this->copy->copy(
            'pricing_price_history',
            ['id', 'variant_id', 'currency', 'gross_amount', 'net_amount', 'vat_amount', 'vat_rate_bp', 'tax_class', 'changed_at', 'source', 'actor_id', 'actor_name'],
            $this->historyRows($timelines),
        );

        return [\count($timelines), $entries];
    }

    /**
     * Writes the promotions with their variants and the discount codes, in one transaction.
     *
     * @return array{promotions: int, variants: int, codes: int}
     */
    public function loadPromotions(RunContext $context): array
    {
        $promotions = PromotionPlanner::forRun($this->dictionaries, $context)->plan();
        $codes = new DiscountCodePlan($context->namespace, $context->anchor)->codes();

        $variants = 0;
        $this->connection->transactional(function () use ($promotions, $codes, &$variants): void {
            $this->copy->relaxDurability();
            $this->copy->copy(
                'pricing_promotion',
                ['id', 'name', 'type', 'benefit_kind', 'benefit_value', 'category_id', 'minimum_order_gross', 'combines_with_catalog', 'combines_with_cart', 'combines_with_code', 'combines_with_free_delivery', 'starts_at', 'ends_at', 'created_at', 'created_by_id', 'created_by_name', 'updated_at', 'updated_by_id', 'updated_by_name', 'version'],
                array_map(static fn (PromotionSpec $promotion): array => [
                    $promotion->id, $promotion->name, $promotion->type->value, $promotion->benefit->kind()->value, $promotion->benefit->value(), $promotion->categoryId, $promotion->minimumOrderGross,
                    $promotion->combinations->catalog, $promotion->combinations->cart, $promotion->combinations->code, $promotion->combinations->freeDelivery, $promotion->period->startsAt(), $promotion->period->endsAt(),
                    $promotion->createdAt, null, null, $promotion->createdAt, null, null, 1,
                ], $promotions),
            );
            $variants = $this->copy->copy('pricing_promotion_variant', ['promotion_id', 'variant_id'], $this->promotionVariantRows($promotions));
            $this->copy->copy(
                'pricing_discount_code',
                ['id', 'code', 'kind', 'percent_off', 'amount_gross', 'minimum_order_gross', 'starts_at', 'ends_at', 'usage_limit', 'enabled', 'combines_with_catalog', 'combines_with_cart', 'combines_with_free_delivery', 'created_at', 'created_by_id', 'created_by_name', 'updated_at', 'updated_by_id', 'updated_by_name', 'version'],
                array_map(static fn (DiscountCodeSpec $code): array => [
                    $code->id, $code->code->toString(), $code->value->kind()->value,
                    $code->value->percentOff()?->value(), $code->value->amountOff()?->amount(), $code->minimumOrder?->gross(),
                    $code->period->startsAt(), $code->period->endsAt(), $code->usageLimit?->value(), $code->enabled, $code->combinations->catalog, $code->combinations->cart, $code->combinations->freeDelivery,
                    $code->createdAt, null, null, $code->createdAt, null, null, 1,
                ], $codes),
            );
        });

        return ['promotions' => \count($promotions), 'variants' => $variants, 'codes' => \count($codes)];
    }

    /**
     * @param array<string, PriceTimeline> $timelines by the id of the variant
     *
     * @return \Generator<int, list<mixed>>
     */
    private function priceRows(array $timelines): \Generator
    {
        foreach ($timelines as $variantId => $timeline) {
            $entries = $timeline->entries();
            $current = $entries[array_key_last($entries)];

            yield [$variantId, 'PLN', $current->gross, $current->net, $current->vat, $current->rateBasisPoints, $current->taxClass, \count($entries), $current->changedAt];
        }
    }

    /**
     * @param array<string, PriceTimeline> $timelines by the id of the variant
     *
     * @return \Generator<int, list<mixed>>
     */
    private function historyRows(array $timelines): \Generator
    {
        foreach ($timelines as $variantId => $timeline) {
            foreach ($timeline->entries() as $entry) {
                yield [$entry->id, $variantId, 'PLN', $entry->gross, $entry->net, $entry->vat, $entry->rateBasisPoints, $entry->taxClass, $entry->changedAt, $entry->source, $entry->actorId, $entry->actorName];
            }
        }
    }

    /**
     * @param list<PromotionSpec> $promotions
     *
     * @return \Generator<int, list<mixed>>
     */
    private function promotionVariantRows(array $promotions): \Generator
    {
        foreach ($promotions as $promotion) {
            foreach ($promotion->variantIds as $variantId) {
                yield [$promotion->id, $variantId];
            }
        }
    }
}
