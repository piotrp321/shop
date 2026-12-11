<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Shared\Domain\WarsawDay;

/**
 * The days of a sales report (Europe/Warsaw, both ends included) and the period before it of as many days, with the
 * step of the chart and its buckets. A day is from its midnight to the next one, so the day the clocks change has 23
 * or 25 hours (and as many hourly buckets).
 */
final readonly class SalesReportRange
{
    /** About ten years: a guard against a request without an end, not a rule of the report (D1). */
    public const int MAX_DAYS = 3660;

    private function __construct(
        /** The midnight of the first day, in Warsaw. */
        public \DateTimeImmutable $start,
        /** The midnight after the last day, in Warsaw. */
        public \DateTimeImmutable $end,
        public int $days,
        public SalesReportGranularity $granularity,
    ) {
    }

    /**
     * @throws \InvalidArgumentException a day that is no date (WarsawDay), a start after the end or a range over MAX_DAYS
     */
    public static function ofDays(string $from, string $to): self
    {
        $start = WarsawDay::start($from) ?? throw new \InvalidArgumentException('The start is no day.');
        $last = WarsawDay::start($to) ?? throw new \InvalidArgumentException('The end is no day.');
        $days = self::daysBetween($start, $last) + 1;
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new \InvalidArgumentException('The range is inverted or too long.');
        }

        return new self($start, $last->modify('+1 day'), $days, SalesReportGranularity::ofDays($days));
    }

    /**
     * The same days by the step of a day, whatever their number: the pages of the export of the days.
     *
     * @throws \InvalidArgumentException as ofDays()
     */
    public static function daily(string $from, string $to): self
    {
        $range = self::ofDays($from, $to);

        return new self($range->start, $range->end, $range->days, SalesReportGranularity::Day);
    }

    /**
     * The days right before this range, as many, with the step of this range.
     */
    public function previous(): self
    {
        return new self($this->start->modify(\sprintf('-%d days', $this->days)), $this->start, $this->days, $this->granularity);
    }

    public function firstDay(): string
    {
        return $this->start->format('Y-m-d');
    }

    public function lastDay(): string
    {
        return $this->end->modify('-1 day')->format('Y-m-d');
    }

    /**
     * The starts of the buckets of the chart, in Warsaw: whole hours from the first midnight, the days, the weeks of 7
     * days from the first day, the months (the first one from the first day).
     *
     * @return list<\DateTimeImmutable>
     */
    public function buckets(): array
    {
        $buckets = [];
        switch ($this->granularity) {
            case SalesReportGranularity::Hour:
                $hours = intdiv($this->end->getTimestamp() - $this->start->getTimestamp(), 3600);
                for ($i = 0; $i < $hours; ++$i) {
                    $buckets[] = $this->start->setTimestamp($this->start->getTimestamp() + 3600 * $i);
                }
                break;
            case SalesReportGranularity::Day:
            case SalesReportGranularity::Week:
                $step = SalesReportGranularity::Day === $this->granularity ? 1 : 7;
                for ($i = 0; $i < $this->days; $i += $step) {
                    $buckets[] = $this->start->modify(\sprintf('+%d days', $i));
                }
                break;
            case SalesReportGranularity::Month:
                $buckets[] = $this->start;
                [$year, $month] = [(int) $this->start->format('Y'), (int) $this->start->format('n')];
                while (true) {
                    [$year, $month] = 12 === $month ? [$year + 1, 1] : [$year, $month + 1];
                    $next = $this->start->setDate($year, $month, 1);
                    if ($next >= $this->end) {
                        break;
                    }
                    $buckets[] = $next;
                }
                break;
        }

        return $buckets;
    }

    /**
     * The index of the calendar month of the first day (year × 12 + month - 1), from which the buckets of months count.
     */
    public function firstMonthIndex(): int
    {
        return (int) $this->start->format('Y') * 12 + (int) $this->start->format('n') - 1;
    }

    private static function daysBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $days = new \DateTimeImmutable($from->format('Y-m-d'), new \DateTimeZone('UTC'))->diff(new \DateTimeImmutable($to->format('Y-m-d'), new \DateTimeZone('UTC')))->days;

        return $from <= $to ? $days : -$days;
    }
}
