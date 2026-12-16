<?php

declare(strict_types=1);

namespace App\Ordering\Application\ReadModel;

use App\Ordering\Application\Port\SalesHoursRebuild;

/**
 * The sales part of ordering:read-models:rebuild: rebuilds every hour with paid orders, completed refunds or rows of
 * sales, then every day with paid orders or rows of the products, from the first one on, each in a transaction of its
 * own (SalesHoursRebuild), so it is correct while payments and refunds come in, may be stopped at any point and run
 * again from the start. Hours and days without either are skipped: an addition there after the rebuild looked adds
 * itself to an empty hour or day, which is right.
 */
final readonly class SalesRebuild
{
    private const int PROGRESS_EVERY = 1000;

    public function __construct(private SalesHoursRebuild $hours)
    {
    }

    /**
     * @param \Closure(string): void $report takes a progress line every 1000 hours or days
     *
     * @return string the summary
     *
     * @throws \Throwable when an hour or a day cannot be rebuilt; the ones before it stay rebuilt
     */
    public function run(\Closure $report): string
    {
        $rebuilt = 0;
        $orders = 0;
        $gross = 0;
        $hour = $this->hours->nextHour(null);
        while (null !== $hour) {
            $totals = $this->hours->rebuild($hour);
            ++$rebuilt;
            $orders += $totals->orderCount;
            $gross += $totals->gross;
            if (0 === $rebuilt % self::PROGRESS_EVERY) {
                $report(\sprintf('sales: %d hours rebuilt, up to %s UTC', $rebuilt, $hour->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i')));
            }
            $hour = $this->hours->nextHour($hour->modify('+1 hour'));
        }

        $days = 0;
        $products = 0;
        $day = $this->hours->nextDay(null);
        while (null !== $day) {
            $products += $this->hours->rebuildDay($day);
            ++$days;
            if (0 === $days % self::PROGRESS_EVERY) {
                $report(\sprintf('sales: %d days of products rebuilt, up to %s', $days, $day));
            }
            $day = $this->hours->nextDay(new \DateTimeImmutable($day)->modify('+1 day')->format('Y-m-d'));
        }

        return \sprintf('sales: %d hours rebuilt, %d orders, %d grosze; %d days of products, %d rows', $rebuilt, $orders, $gross, $days, $products);
    }
}
