<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * Rebuilds the sales read models from the orders, correct while payments and refunds add to them.
 *
 * Hours: one at a time, each creates its 16 rows when missing and locks them before it counts the orders paid and the
 * refunds completed in it, and writes them in the same transaction (spec ADMIN-FEATURES, „Wdrożenie”). An addition that
 * has not committed when the hour is counted adds itself after the rebuild of the hour (it waits for the lock); one that
 * committed before is counted.
 *
 * Days of the products: one at a time, each under the exclusive advisory lock of the day, which a payment takes shared
 * before it adds to the day: the rebuild waits for the payments in progress and the later ones wait for it.
 */
interface SalesHoursRebuild
{
    /**
     * The first hour (its start, UTC) from $from on (inclusive) with a paid order, a completed refund or rows of sales;
     * from the very first one without $from. Null when there is none.
     */
    public function nextHour(?\DateTimeImmutable $from): ?\DateTimeImmutable;

    /**
     * Rewrites the rows of the hour from the orders paid and the refunds completed in it, in a transaction of its own:
     * one row per shard with either, no row for a shard without (so the rows are exactly those the additions would have
     * written).
     *
     * @return SalesTotals the orders of the hour
     */
    public function rebuild(\DateTimeImmutable $hour): SalesTotals;

    /**
     * The first day of the Polish calendar (Y-m-d) from $from on (inclusive) with a paid order or rows of the products;
     * from the very first one without $from. Null when there is none.
     */
    public function nextDay(?string $from): ?string;

    /**
     * Rewrites the rows of the products of the day (Y-m-d) from the orders paid in it, in a transaction of its own.
     *
     * @return int the number of products sold that day
     */
    public function rebuildDay(string $day): int;
}
