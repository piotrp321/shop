<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing;

use App\Pricing\Application\Port\ActivePromotion;
use App\Pricing\Application\Port\ActivePromotions;
use App\Pricing\Application\Port\OmnibusHistory;
use App\Pricing\Domain\Basket\CartPromotion;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\CatalogPromotion;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\PriorPrice;
use App\Pricing\Domain\Promotion\PriorPromotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionPeriod;

/**
 * Stored promotions and price history as the read ports of the effective price and the Omnibus price see them, with
 * the calls each read got. A promotion of a category is listed here by the variants it covers now (the double has no
 * categories); the Omnibus read gives it with its category id.
 */
final class InMemoryPromotionPrices implements ActivePromotions, OmnibusHistory
{
    /** @var list<array{promotion: ActivePromotion, variantIds: list<string>, categoryId: ?string}> */
    private array $promotions = [];
    /** @var list<CartPromotion> */
    private array $cartPromotions = [];
    /** @var array<string, list<PriorPrice>> by variant id, oldest first */
    private array $history = [];
    /** @var list<array{list<string>, \DateTimeImmutable}> the ids and the moment of every at() call */
    public array $activeReads = [];
    /** @var list<array<string, string>> the product by variant id given to every at() call */
    public array $productMaps = [];
    /** @var list<\DateTimeImmutable> the moment of every cartAt() call */
    public array $cartReads = [];
    /** @var list<list<string>> the variant ids of every prices() call */
    public array $priceReads = [];
    /** @var list<list<string>> the variant ids of every promotions() call */
    public array $promotionReads = [];

    /**
     * A catalog promotion of a percent.
     *
     * @param list<string> $variantIds the variants it applies to (of a category: the ones it covers now)
     */
    public function promotion(string $id, string $name, int $percentOff, string $startsAt, string $endsAt, array $variantIds, ?string $categoryId = null): self
    {
        return $this->catalog($id, $name, PromotionBenefit::percent(PercentOff::of($percentOff)), $startsAt, $endsAt, $variantIds, $categoryId);
    }

    /**
     * A catalog promotion of an amount in grosze.
     *
     * @param list<string> $variantIds
     */
    public function amountPromotion(string $id, string $name, int $amount, string $startsAt, string $endsAt, array $variantIds, ?string $categoryId = null): self
    {
        return $this->catalog($id, $name, PromotionBenefit::of(BenefitKind::Amount, $amount), $startsAt, $endsAt, $variantIds, $categoryId);
    }

    public function cartPromotion(CartPromotion $promotion): self
    {
        $this->cartPromotions[] = $promotion;

        return $this;
    }

    public function price(string $variantId, string $changedAt, int $gross): self
    {
        $this->history[$variantId][] = new PriorPrice(new \DateTimeImmutable($changedAt), GrossPrice::pln($gross));

        return $this;
    }

    public function at(array $variantIds, \DateTimeImmutable $moment, array $products = []): array
    {
        $keys = array_map(static fn ($id): string => $id->toString(), $variantIds);
        $this->activeReads[] = [$keys, $moment];
        $this->productMaps[] = array_map(static fn ($id): string => $id->toString(), $products);
        $active = [];
        foreach ($this->promotions as ['promotion' => $promotion, 'variantIds' => $ids]) {
            if (!$promotion->period->isActiveAt($moment)) {
                continue;
            }
            foreach (array_intersect($keys, $ids) as $key) {
                $active[$key][] = $promotion;
            }
        }

        return $active;
    }

    public function cartAt(\DateTimeImmutable $moment): array
    {
        $this->cartReads[] = $moment;

        return $this->cartPromotions;
    }

    public function prices(array $variantIds, \DateTimeImmutable $since): array
    {
        $this->priceReads[] = array_map(static fn ($id): string => $id->toString(), $variantIds);
        $prices = [];
        foreach ($variantIds as $variantId) {
            $before = null;
            $after = [];
            foreach ($this->history[$variantId->toString()] ?? [] as $entry) {
                if ($entry->changedAt < $since) {
                    $before = $entry;
                } else {
                    $after[] = $entry;
                }
            }
            $entries = null === $before ? $after : [$before, ...$after];
            if ([] !== $entries) {
                $prices[$variantId->toString()] = $entries;
            }
        }

        return $prices;
    }

    public function promotions(array $variantIds, \DateTimeImmutable $since): array
    {
        $keys = array_map(static fn ($id): string => $id->toString(), $variantIds);
        $this->promotionReads[] = $keys;
        $ofVariants = [];
        $ofCategories = [];
        foreach ($this->promotions as ['promotion' => $promotion, 'variantIds' => $ids, 'categoryId' => $categoryId]) {
            if ($promotion->period->endsAt() <= $since) {
                continue;
            }
            if (null !== $categoryId) {
                $ofCategories[] = new PriorPromotion($promotion->period, $promotion->promotion, $categoryId);
                continue;
            }
            foreach (array_intersect($keys, $ids) as $key) {
                $ofVariants[$key][] = new PriorPromotion($promotion->period, $promotion->promotion);
            }
        }

        return [$ofVariants, $ofCategories];
    }

    /**
     * @param list<string> $variantIds
     */
    private function catalog(string $id, string $name, PromotionBenefit $benefit, string $startsAt, string $endsAt, array $variantIds, ?string $categoryId): self
    {
        $this->promotions[] = [
            'promotion' => new ActivePromotion(
                new CatalogPromotion(PromotionId::fromString($id), $benefit, Combinations::defaultsFor(DiscountType::Catalog)),
                $name,
                PromotionPeriod::of(new \DateTimeImmutable($startsAt), new \DateTimeImmutable($endsAt)),
            ),
            'variantIds' => $variantIds,
            'categoryId' => $categoryId,
        ];

        return $this;
    }
}
