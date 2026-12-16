<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * The term of the answer to a complaint (docs/features/post-sale/spec.md, R13; art. 7a of the consumer rights act): 14
 * days from the day the shop received it, the day of the receipt not counted (art. 111 § 2 of the civil code), to the
 * end of the 14th day after it in Europe/Warsaw; a term ending on a Saturday or a statutory day off ends on the next day
 * that is neither (art. 115 of the civil code). A request that is no complaint has no such term (the term of the refund
 * of a withdrawal is the one of the return).
 */
final readonly class ComplaintAnswerDeadline
{
    private const string ZONE = 'Europe/Warsaw';
    private const int DAYS = 14;
    /** The fixed statutory days off (the act on days off work), as month-day. */
    private const array FIXED_DAYS_OFF = ['01-01', '01-06', '05-01', '05-03', '08-15', '11-01', '11-11', '12-25', '12-26'];
    /** Christmas Eve is a day off from 2025. */
    private const int CHRISTMAS_EVE_FROM = 2025;

    /**
     * The last day to answer (midnight in Europe/Warsaw at its start); null for a request that is no complaint.
     */
    public static function lastDayOf(ReturnRequestKind $kind, \DateTimeImmutable $submittedAt): ?\DateTimeImmutable
    {
        if (ReturnRequestKind::Complaint !== $kind) {
            return null;
        }

        return self::lastDayFrom(self::dayOf($submittedAt));
    }

    /**
     * Whether a request waiting for the decision is past the term of its answer at the moment.
     */
    public static function isOverdue(ReturnRequestKind $kind, ReturnRequestStatus $status, \DateTimeImmutable $submittedAt, \DateTimeImmutable $now): bool
    {
        $lastDay = self::lastDayOf($kind, $submittedAt);

        return ReturnRequestStatus::Submitted === $status && null !== $lastDay && $now >= $lastDay->modify('+1 day');
    }

    /**
     * The complaints submitted before this moment are past the term at $now: the start of the first day of receipt whose
     * last day has not ended yet (the last day grows with the day of the receipt, so the same rule as isOverdue() is one
     * bound of submittedAt for a query).
     */
    public static function overdueSubmittedBefore(\DateTimeImmutable $now): \DateTimeImmutable
    {
        $today = self::dayOf($now);
        $day = $today->modify('-'.self::DAYS.' days');
        while (self::lastDayFrom($day->modify('-1 day')) >= $today) {
            $day = $day->modify('-1 day');
        }

        return $day;
    }

    private static function lastDayFrom(\DateTimeImmutable $receipt): \DateTimeImmutable
    {
        $day = $receipt->modify('+'.self::DAYS.' days');
        while (self::isDayOff($day)) {
            $day = $day->modify('+1 day');
        }

        return $day;
    }

    private static function isDayOff(\DateTimeImmutable $day): bool
    {
        if ((int) $day->format('N') >= 6 || \in_array($day->format('m-d'), self::FIXED_DAYS_OFF, true)) {
            return true;
        }
        $year = (int) $day->format('Y');
        if ('12-24' === $day->format('m-d') && $year >= self::CHRISTMAS_EVE_FROM) {
            return true;
        }
        // Easter Monday and Corpus Christi (Easter Sunday and Pentecost are Sundays).
        $sinceEaster = (int) self::easterOf($year)->diff($day->setTime(0, 0))->format('%r%a');

        return 1 === $sinceEaster || 60 === $sinceEaster;
    }

    /**
     * Easter Sunday of the Gregorian calendar (the anonymous Gregorian algorithm), midnight in Europe/Warsaw.
     */
    private static function easterOf(int $year): \DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $dayOfMonth = ($h + $l - 7 * $m + 114) % 31 + 1;

        return new \DateTimeImmutable(\sprintf('%04d-%02d-%02d', $year, $month, $dayOfMonth), new \DateTimeZone(self::ZONE));
    }

    private static function dayOf(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTimezone(new \DateTimeZone(self::ZONE))->setTime(0, 0);
    }
}
