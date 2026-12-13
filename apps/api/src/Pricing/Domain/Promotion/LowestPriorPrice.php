<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

use App\Pricing\Domain\Price\GrossPrice;

/**
 * The Omnibus price of a variant in a promotion (decision R7): the lowest effective price of the 30 days before the
 * moment from which its current lowered price is in force. The effective price at a moment is the catalog price then,
 * lowered by the best of the catalog promotions that covered the variant then (EffectivePrice::best): those listing it
 * and those of a category that held its product at that moment (CategoryMembership). The moment T0 is the start of the
 * last unbroken stretch of the current price, so overlapping promotions, a promotion that starts covering the product
 * when it joins a category and a change of an amount promotion are read as they were. Computed from the stored
 * history, never materialized.
 *
 * The stretch is looked for at most LOOKBACK_DAYS back (a promotion lasts at most 90 days): a price unchanged for
 * longer is taken as in force since then. All moments are compared in UTC days of 24 hours.
 */
final class LowestPriorPrice
{
    public const int WINDOW_DAYS = 30;
    public const int LOOKBACK_DAYS = 90;

    /**
     * The earliest moment whose prices the Omnibus price at now may need: the history, promotions and changes of
     * categories since then are its input.
     */
    public static function horizon(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return self::daysBefore($now, self::LOOKBACK_DAYS + self::WINDOW_DAYS);
    }

    /**
     * @param GrossPrice              $current    the effective price now (lower than the catalog price: the variant is in a promotion)
     * @param list<PriorPrice>        $history    the entries of the variant since the horizon and the last one before it;
     *                                            of entries of the same moment the later in the list is the price
     * @param list<PriorPromotion>    $promotions the catalog promotions of the variant and of every category whose period
     *                                            intersects the horizon
     * @param CategoryMembership|null $membership the categories of the product since the horizon; null when no promotion
     *                                            of a category is among the promotions
     *
     * @return GrossPrice|null null when the variant had no price in the 30 days (there was no price to lower)
     */
    public static function of(\DateTimeImmutable $now, GrossPrice $current, array $history, array $promotions, ?CategoryMembership $membership, string $productId): ?GrossPrice
    {
        $horizon = self::horizon($now);
        // A stable sort: of entries of the same moment the later one in the list stays the later one.
        usort($history, static fn (PriorPrice $a, PriorPrice $b): int => $a->changedAt <=> $b->changedAt);

        $boundaries = [$horizon->format('U.u') => $horizon];
        $add = static function (\DateTimeImmutable $moment) use (&$boundaries, $horizon, $now): void {
            if ($moment > $horizon && $moment < $now) {
                $boundaries[$moment->format('U.u')] = $moment;
            }
        };
        foreach ($history as $entry) {
            $add($entry->changedAt);
        }
        foreach ($promotions as $promotion) {
            $add($promotion->period->startsAt());
            $add($promotion->period->endsAt());
        }
        foreach ($membership?->changesOf($productId) ?? [] as $moment) {
            $add($moment);
        }
        usort($boundaries, static fn (\DateTimeImmutable $a, \DateTimeImmutable $b): int => $a <=> $b);

        // The segments [start, next start) with their constant effective price; the last one ends at now.
        $segments = [];
        foreach ($boundaries as $index => $start) {
            $segments[] = [$start, $boundaries[$index + 1] ?? $now, self::effectiveAt($start, $history, $promotions, $membership, $productId)];
        }

        $since = self::daysBefore($now, self::LOOKBACK_DAYS);
        $from = $now;
        for ($index = \count($segments) - 1; $index >= 0; --$index) {
            [$start, , $price] = $segments[$index];
            if (null === $price || $price->amount() !== $current->amount()) {
                break;
            }
            $from = $start;
        }
        $from = max($from, $since);

        $windowStart = self::daysBefore($from, self::WINDOW_DAYS);
        $lowest = null;
        foreach ($segments as [$start, $end, $price]) {
            if (null !== $price && $start < $from && $end > $windowStart && (null === $lowest || $price->amount() < $lowest->amount())) {
                $lowest = $price;
            }
        }

        return $lowest;
    }

    /**
     * @param list<PriorPrice>     $history    ordered by the moment of the change
     * @param list<PriorPromotion> $promotions
     */
    private static function effectiveAt(\DateTimeImmutable $moment, array $history, array $promotions, ?CategoryMembership $membership, string $productId): ?GrossPrice
    {
        $catalog = null;
        foreach ($history as $entry) {
            if ($entry->changedAt > $moment) {
                break;
            }
            $catalog = $entry->gross;
        }
        if (null === $catalog) {
            return null;
        }

        $covering = null;
        $active = [];
        foreach ($promotions as $promotion) {
            if (!$promotion->period->isActiveAt($moment)) {
                continue;
            }
            if (null !== $promotion->categoryId) {
                $covering ??= $membership?->coveringAt($productId, $moment) ?? [];
                if (!isset($covering[$promotion->categoryId])) {
                    continue;
                }
            }
            $active[] = $promotion->promotion;
        }

        return EffectivePrice::best($catalog, $active)[0];
    }

    private static function daysBefore(\DateTimeImmutable $moment, int $days): \DateTimeImmutable
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->modify('-'.$days.' days');
    }
}
