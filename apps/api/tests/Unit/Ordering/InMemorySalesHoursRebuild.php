<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering;

use App\Ordering\Application\Port\SalesHoursRebuild;
use App\Ordering\Application\Port\SalesTotals;

/**
 * Hours and days with sales to rebuild, in memory: the rebuilt hours and days are recorded in order; an hour may fail.
 */
final class InMemorySalesHoursRebuild implements SalesHoursRebuild
{
    /** @var list<string> the rebuilt hours (UTC, Y-m-d H:i), in order */
    public array $rebuilt = [];

    /** @var list<string> the rebuilt days (Y-m-d), in order */
    public array $rebuiltDays = [];

    /**
     * @param array<string, SalesTotals> $hours the totals by hour (UTC, Y-m-d H:i)
     * @param array<string, int>         $days  the products sold by day (Y-m-d)
     */
    public function __construct(private readonly array $hours, private readonly ?string $failingHour = null, private readonly array $days = [])
    {
    }

    public function nextHour(?\DateTimeImmutable $from): ?\DateTimeImmutable
    {
        $next = null;
        foreach (array_keys($this->hours) as $hour) {
            $start = new \DateTimeImmutable($hour.'+00:00');
            if ((null === $from || $start >= $from) && (null === $next || $start < $next)) {
                $next = $start;
            }
        }

        return $next;
    }

    public function rebuild(\DateTimeImmutable $hour): SalesTotals
    {
        $key = $hour->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i');
        if ($key === $this->failingHour) {
            throw new \RuntimeException('the database went away');
        }
        $this->rebuilt[] = $key;

        return $this->hours[$key];
    }

    public function nextDay(?string $from): ?string
    {
        $next = null;
        foreach (array_keys($this->days) as $day) {
            if ((null === $from || $day >= $from) && (null === $next || $day < $next)) {
                $next = $day;
            }
        }

        return $next;
    }

    public function rebuildDay(string $day): int
    {
        $this->rebuiltDays[] = $day;

        return $this->days[$day];
    }
}
