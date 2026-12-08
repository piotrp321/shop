<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Shared\Domain\WarsawDay;

/**
 * The days of the order list between which orders were placed: days of Europe/Warsaw (`YYYY-MM-DD`, both ends
 * included), as the instants [`from`, `before`) in UTC. A day is from its midnight to the next one, so the day the
 * clocks change has 23 or 25 hours.
 */
final readonly class OrderPlacedRange
{
    private function __construct(
        /** The first instant of the range, null when it has no start. */
        public ?\DateTimeImmutable $from,
        /** The first instant after the range, null when it has no end. */
        public ?\DateTimeImmutable $before,
    ) {
    }

    /**
     * @throws InvalidBackofficeOrderList a day that is no date, or a start after the end
     */
    public static function fromDays(?string $from, ?string $to): self
    {
        $start = null === $from ? null : self::dayStart($from) ?? throw InvalidBackofficeOrderList::placedDay();
        $last = null === $to ? null : self::dayStart($to) ?? throw InvalidBackofficeOrderList::placedDay();
        if (null !== $start && null !== $last && $start > $last) {
            throw InvalidBackofficeOrderList::invertedRange();
        }

        return new self(
            $start?->setTimezone(new \DateTimeZone('UTC')),
            $last?->modify('+1 day')->setTimezone(new \DateTimeZone('UTC')),
        );
    }

    /**
     * The midnight of the day in Warsaw, null for text that is not a day (a format, a date that does not exist, a year
     * outside 2000–2999).
     */
    /**
     * The midnight of the day in Warsaw, null for text that is not a day (WarsawDay).
     */
    public static function dayStart(string $day): ?\DateTimeImmutable
    {
        return WarsawDay::start($day);
    }

    public function isEmpty(): bool
    {
        return null === $this->from && null === $this->before;
    }
}
