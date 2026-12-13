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
 * The input is the history since a horizon (and the last entry before it). Overlapping promotions may hold the same
 * price for longer than one promotion lasts, so the stretch has no limit: when it, or its window, reaches back before
 * the horizon of the input, the result is `false` and the caller reads again from an earlier horizon (earlier()). All
 * moments are compared in UTC days of 24 hours.
 */
final class LowestPriorPrice
{
    public const int WINDOW_DAYS = 30;
    /** The depth of one read of the history: a promotion of 90 days and the window before it. */
    public const int READ_DAYS = 120;

    /**
     * The horizon of the first read for the Omnibus price at now: the history, promotions and changes of categories
     * since then are its input.
     */
    public static function horizon(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return self::daysBefore($now, self::READ_DAYS);
    }

    /**
     * The horizon of the next read when the input since $horizon did not reach back far enough: twice as far before now,
     * so a reduction held for years takes a few reads (120, 240, 480 days...), not one for every 120 days.
     */
    public static function earlier(\DateTimeImmutable $horizon, \DateTimeImmutable $now): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.(2 * $horizon->getTimestamp() - $now->getTimestamp()));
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
     * @param \DateTimeImmutable|null $horizon    the moment since which the input is complete (default: horizon())
     *
     * @return GrossPrice|false|null null when the variant had no price in the 30 days (there was no price to lower);
     *                               false when the stretch or its window reaches back before the horizon while the
     *                               variant had a price then: the input since an earlier horizon decides
     */
    public static function of(\DateTimeImmutable $now, GrossPrice $current, array $history, array $promotions, ?CategoryMembership $membership, string $productId, ?\DateTimeImmutable $horizon = null): GrossPrice|false|null
    {
        $horizon ??= self::horizon($now);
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

        $from = $now;
        for ($index = \count($segments) - 1; $index >= 0; --$index) {
            [$start, , $price] = $segments[$index];
            if (null === $price || $price->amount() !== $current->amount()) {
                break;
            }
            $from = $start;
        }

        $windowStart = self::daysBefore($from, self::WINDOW_DAYS);
        // Before the horizon only the last entry is known: an earlier price, promotion or category may have counted.
        if ($windowStart < $horizon && [] !== $history && $history[0]->changedAt < $horizon) {
            return false;
        }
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
