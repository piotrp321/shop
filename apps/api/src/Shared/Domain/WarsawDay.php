<?php

declare(strict_types=1);

namespace App\Shared\Domain;

/**
 * A day of a date filter of the panel (`YYYY-MM-DD`, a day of Europe/Warsaw): the lists of orders and of invoices take
 * their ranges of days as the instants from the midnight of the first day to the midnight after the last one, so the
 * day the clocks change has 23 or 25 hours.
 */
final class WarsawDay
{
    private const string TIME_ZONE = 'Europe/Warsaw';
    private const string DAY = '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D';
    private const int FIRST_YEAR = 2000;
    private const int LAST_YEAR = 2999;

    /**
     * The midnight of the day in Warsaw, null for text that is not a day (a format, a date that does not exist, a year
     * outside 2000–2999).
     */
    public static function start(string $day): ?\DateTimeImmutable
    {
        if (1 !== preg_match(self::DAY, $day, $parts)) {
            return null;
        }
        [, $year, $month, $date] = array_map(intval(...), $parts);
        if ($year < self::FIRST_YEAR || $year > self::LAST_YEAR || !checkdate($month, $date, $year)) {
            return null;
        }

        return new \DateTimeImmutable($day.' 00:00:00', new \DateTimeZone(self::TIME_ZONE));
    }
}
