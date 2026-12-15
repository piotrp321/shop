<?php

declare(strict_types=1);

namespace App\Pricing\Application\Demo;

use App\Pricing\Application\Command\PlanPromotion;
use App\Pricing\Application\Command\PromotionTerms;
use App\Pricing\Application\Port\CatalogCategories;
use App\Pricing\Application\Port\Clock;
use App\Pricing\Application\Port\VariantsForPricing;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionType;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Plans the demo promotions through PlanPromotion (the `command.bus`, injected by the parameter name) without an actor,
 * each starting now and lasting its days: the boundaries are scheduled like those of a promotion of the panel. A
 * variant belongs to the first promotion whose patterns match its key, so the periods of promotions of variants never
 * overlap; a cart promotion has no variants. Run after the
 * prices (a variant of a promotion needs a current price).
 */
final readonly class DemoPromotionSeeder
{
    public function __construct(
        private VariantsForPricing $variants,
        private MessageBusInterface $commandBus,
        private Clock $clock,
        private CatalogCategories $categories,
    ) {
    }

    /**
     * @return list<string> what stops the seed: a promotion without a variant, or with more than a promotion may have
     */
    public function problems(DemoPromotionList $promotions): array
    {
        $problems = [];
        foreach ($this->variantIdsByPromotion($promotions) as $index => $variantIds) {
            $promotion = $promotions->promotions()[$index];
            $name = $promotion->name;
            if ($promotion->isCart()) {
                continue;
            }
            if ($promotion->isCategory()) {
                if ([] === $this->categories->idsBySlugPath([(string) $promotion->category])) {
                    $problems[] = \sprintf('no category "%s" exists for the promotion "%s"', $promotion->category, $name);
                }

                continue;
            }
            if ([] === $variantIds) {
                $problems[] = \sprintf('no demo variant is left for the promotion "%s"', $name);
            } elseif (\count($variantIds) > Promotion::MAX_VARIANTS) {
                $problems[] = \sprintf('the promotion "%s" covers %d demo variants, at most %d are allowed', $name, \count($variantIds), Promotion::MAX_VARIANTS);
            }
        }

        return $problems;
    }

    /**
     * Each promotion is planned in its own transaction. The variants must have prices and no promotion yet (see
     * PricingReset).
     *
     * @return int the number of promotions planned
     *
     * @throws \RuntimeException before any promotion is planned, when `problems` is not empty
     */
    public function seed(DemoPromotionList $promotions): int
    {
        $problems = $this->problems($promotions);
        if ([] !== $problems) {
            throw new \RuntimeException('The demo promotions cannot be planned: '.implode('; ', $problems).'.');
        }

        $now = $this->clock->now();
        foreach ($this->variantIdsByPromotion($promotions) as $index => $variantIds) {
            $promotion = $promotions->promotions()[$index];
            $starts = $now->modify(\sprintf('+%d days', $promotion->startsInDays));
            $this->commandBus->dispatch(PlanPromotion::bySeed(
                Uuid::v7()->toRfc4122(),
                $promotion->name,
                $this->terms($promotion, $variantIds),
                $starts->modify(\sprintf('+%d days', $promotion->days)),
                $promotion->startsInDays > 0 ? $starts : null,
            ));
        }

        return \count($promotions->promotions());
    }

    /**
     * The terms of the promotion with the combinations of decision R5 for its kind: a catalog promotion combines with a
     * cart promotion, a code and the free delivery, a cart discount with a catalog promotion and the free delivery, the
     * free delivery with every kind.
     *
     * @param list<string> $variantIds
     */
    private function terms(DemoPromotion $promotion, array $variantIds): PromotionTerms
    {
        $own = match (true) {
            !$promotion->isCart() => DiscountType::Catalog,
            BenefitKind::FreeDelivery->value === $promotion->benefitKind => DiscountType::FreeDelivery,
            default => DiscountType::Cart,
        };
        $combinations = Combinations::defaultsFor($own);

        return new PromotionTerms(
            $promotion->isCart() ? PromotionType::Cart->value : PromotionType::Catalog->value,
            $promotion->benefitKind,
            $promotion->benefitValue,
            $variantIds,
            null === $promotion->category ? null : ($this->categories->idsBySlugPath([$promotion->category])[$promotion->category] ?? null),
            $promotion->minimumOrderGross,
            $combinations->catalog,
            $combinations->cart,
            $combinations->code,
            $combinations->freeDelivery,
        );
    }

    /**
     * @return array<int, list<string>> variant ids by the index of the promotion, in id order; every index is present
     */
    private function variantIdsByPromotion(DemoPromotionList $promotions): array
    {
        $byPromotion = array_fill(0, \count($promotions->promotions()), []);
        foreach (CatalogVariantPages::of($this->variants) as $variant) {
            foreach ($promotions->promotions() as $index => $promotion) {
                if (!$promotion->isCategory() && $promotion->matches($variant->key)) {
                    $byPromotion[$index][] = $variant->id->toString();

                    break;
                }
            }
        }

        return $byPromotion;
    }
}
