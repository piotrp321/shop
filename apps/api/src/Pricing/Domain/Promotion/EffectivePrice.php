<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Price\PriceBreakdown;
use App\Pricing\Domain\Price\VariantPrice;
use App\Pricing\Domain\Tax\VatRates;

/**
 * The price a variant is sold at, at a moment: its current catalog price lowered by the best of the catalog promotions
 * that apply to it then (decision R2): the lowest promotional price, never a sum of discounts. Of two with the same
 * price the one that combines with more kinds of discount wins, then the lower id, so the choice is deterministic. An
 * amount promotion that does not lower the price (an amount at or above it) is passed over. The promotional gross
 * comes from PromotionalPrice, its net and VAT from PriceBreakdown at the rate of the catalog price. A variant without
 * a current catalog price (see VariantPrice::isCurrent) has no effective price; a promotion does not change that.
 */
final readonly class EffectivePrice
{
    private function __construct(
        private PriceBreakdown $breakdown,
        private GrossPrice $regularGross,
        private ?CatalogPromotion $promotion,
    ) {
    }

    /**
     * @param list<CatalogPromotion> $promotions the catalog promotions that apply to the variant at the moment
     */
    public static function of(VariantPrice $catalog, VatRates $rates, array $promotions): ?self
    {
        if (!$catalog->isCurrent($rates)) {
            return null;
        }
        $regular = $catalog->breakdown();
        [$gross, $winner] = self::best($regular->gross(), $promotions);
        if (null === $winner) {
            return new self($regular, $regular->gross(), null);
        }

        return new self(PriceBreakdown::fromGross($gross, $regular->rate()), $regular->gross(), $winner);
    }

    /**
     * The lowest promotional gross of a catalog gross and the promotion that gives it (the rule of the class), or the
     * catalog gross without a promotion when none lowers it. Also for the Omnibus price at past moments.
     *
     * @param list<CatalogPromotion> $promotions
     *
     * @return array{GrossPrice, CatalogPromotion|null}
     */
    public static function best(GrossPrice $catalog, array $promotions): array
    {
        $bestGross = $catalog;
        $winner = null;
        foreach ($promotions as $promotion) {
            $gross = PromotionalPrice::of($catalog, $promotion->benefit);
            if (null === $gross) {
                continue;
            }
            if (null === $winner || self::beats($gross, $promotion, $bestGross, $winner)) {
                $bestGross = $gross;
                $winner = $promotion;
            }
        }

        return [$bestGross, $winner];
    }

    public function breakdown(): PriceBreakdown
    {
        return $this->breakdown;
    }

    /**
     * The catalog gross.
     */
    public function regularGross(): GrossPrice
    {
        return $this->regularGross;
    }

    /**
     * The catalog promotion that gives the price, null at the catalog price.
     */
    public function promotion(): ?CatalogPromotion
    {
        return $this->promotion;
    }

    private static function beats(GrossPrice $gross, CatalogPromotion $promotion, GrossPrice $bestGross, CatalogPromotion $best): bool
    {
        return [$gross->amount(), -$promotion->combinations->count(), $promotion->id->toString()]
            < [$bestGross->amount(), -$best->combinations->count(), $best->id->toString()];
    }
}
