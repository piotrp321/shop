<?php

declare(strict_types=1);

namespace App\DemoData\Pricing;

use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Promotion\EffectivePrice;
use App\Pricing\Domain\Tax\VatRate;

/**
 * The effective price of a variant as a pure function of the instant (spec: "Realizm", "Ceny"): the last entry of its
 * history at or before the instant (the rule the Omnibus price of Pricing reads the history by), lowered by the best of
 * the promotions of the variant running then, [start, end), by the rule of Pricing (EffectivePrice: the lowest price, an
 * amount at or above the price passes over, a tie goes to the promotion that combines with more kinds, then to the lower id). Orders take the price of their
 * lines from here. No database: the history and the promotions are the ones the generator computes from the seed.
 */
final readonly class PriceTimeline
{
    /**
     * @param non-empty-list<PriceEntry> $entries    ascending by instant; of entries of the same instant the later in the list counts
     * @param list<PromotionSpec>        $promotions the promotions of this variant (they may overlap)
     */
    public function __construct(
        private array $entries,
        private array $promotions,
    ) {
    }

    /**
     * @return UnitPrice|null null before the first entry (the variant had no price yet)
     */
    public function effectiveAt(\DateTimeImmutable $at): ?UnitPrice
    {
        $entry = null;
        foreach ($this->entries as $candidate) {
            if ($candidate->changedAt > $at) {
                break;
            }
            $entry = $candidate;
        }
        if (null === $entry) {
            return null;
        }

        $regular = GrossPrice::pln($entry->gross);
        $rate = VatRate::fromBasisPoints($entry->rateBasisPoints);
        $active = [];
        foreach ($this->promotions as $promotion) {
            if ($promotion->isCatalog() && $promotion->period->isActiveAt($at)) {
                $active[$promotion->id] = $promotion;
            }
        }
        [$effective, $winner] = EffectivePrice::best($regular, array_map(static fn (PromotionSpec $promotion) => $promotion->catalogPromotion(), array_values($active)));

        return new UnitPrice($regular, $effective, $rate, null === $winner ? null : $active[$winner->id->toString()]);
    }

    /**
     * @return non-empty-list<PriceEntry>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * @return list<PromotionSpec>
     */
    public function promotions(): array
    {
        return $this->promotions;
    }
}
