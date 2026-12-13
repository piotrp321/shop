<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

use App\Pricing\Domain\Money\Money;
use App\Pricing\Domain\Price\GrossPrice;

/**
 * The gross price of a variant in a catalog promotion, in integers. A percent: the catalog gross less the percent of
 * it rounded down to a grosz (at least 1 grosz stays, the discount of 1 grosz is 0). An amount: the catalog gross less
 * the amount, only for a catalog gross above the amount (decision R2: a variant at or below the amount is passed
 * over, never lowered to a grosz). Net and VAT of it come from PriceBreakdown at the rate of the catalog price.
 */
final class PromotionalPrice
{
    /**
     * @return GrossPrice|null null when the promotion does not lower this price (an amount at or above it)
     */
    public static function of(GrossPrice $catalog, PromotionBenefit $benefit): ?GrossPrice
    {
        $amount = $catalog->amount();
        $lowered = match ($benefit->kind()) {
            BenefitKind::Percent => $amount - $benefit->discountOf($amount),
            BenefitKind::Amount => $amount > ($benefit->amountOff() ?? \PHP_INT_MAX) ? $amount - $benefit->discountOf($amount) : null,
            BenefitKind::FreeDelivery => null,
        };

        return null === $lowered ? null : GrossPrice::of(Money::of($lowered, $catalog->currency()));
    }

    public static function apply(GrossPrice $catalog, PercentOff $percentOff): GrossPrice
    {
        return self::of($catalog, PromotionBenefit::percent($percentOff)) ?? throw new \LogicException('A percent always lowers a price.');
    }
}
