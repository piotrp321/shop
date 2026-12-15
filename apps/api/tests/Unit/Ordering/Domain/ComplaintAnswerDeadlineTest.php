<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Domain;

use App\Ordering\Domain\ComplaintAnswerDeadline;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The term of the answer to a complaint (art. 7a): 14 days counted from the day after the receipt, to the end of the
 * last day in Europe/Warsaw, moved past a Saturday and a statutory day off (art. 115 of the civil code).
 */
final class ComplaintAnswerDeadlineTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lastDays(): iterable
    {
        yield 'a morning in Warsaw' => ['2026-11-05 08:00:00+00:00', '2026-11-19'];
        // 23:30 UTC on the 5th is already the 6th in Warsaw: the day of the receipt is the one of Warsaw.
        yield 'late in the evening, the next day in Warsaw' => ['2026-11-05 23:30:00+00:00', '2026-11-20'];
        yield 'across the change to the winter time' => ['2026-10-20 12:00:00+00:00', '2026-11-03'];
        yield 'across the end of the year' => ['2026-12-25 12:00:00+00:00', '2027-01-08'];
        yield 'ending on a Saturday, moved to Monday' => ['2026-11-07 08:00:00+00:00', '2026-11-23'];
        yield 'ending on a Sunday, moved to Monday' => ['2026-11-08 08:00:00+00:00', '2026-11-23'];
        yield 'ending on Independence Day' => ['2026-10-28 08:00:00+00:00', '2026-11-12'];
        yield 'ending on 1 May, then Saturday and 3 May on Sunday' => ['2026-04-17 08:00:00+00:00', '2026-05-04'];
        yield 'ending on Easter Monday' => ['2027-03-15 08:00:00+00:00', '2027-03-30'];
        yield 'ending on Corpus Christi' => ['2026-05-21 08:00:00+00:00', '2026-06-05'];
        yield 'ending on Christmas Eve, a day off from 2025, then Christmas and a weekend' => ['2025-12-10 08:00:00+00:00', '2025-12-29'];
        yield 'ending on Christmas Eve before 2025, a working day' => ['2024-12-10 08:00:00+00:00', '2024-12-24'];
    }

    #[DataProvider('lastDays')]
    public function testTheLastDayIsTheFourteenthDayAfterTheDayOfTheReceiptInWarsaw(string $submittedAt, string $lastDay): void
    {
        $day = ComplaintAnswerDeadline::lastDayOf(ReturnRequestKind::Complaint, new \DateTimeImmutable($submittedAt));

        self::assertNotNull($day);
        self::assertSame($lastDay.' 00:00:00 Europe/Warsaw', $day->format('Y-m-d H:i:s e'));
    }

    public function testAWithdrawalHasNoTermOfAnswer(): void
    {
        self::assertNull(ComplaintAnswerDeadline::lastDayOf(ReturnRequestKind::Withdrawal, new \DateTimeImmutable('2026-11-05 08:00:00+00:00')));
        self::assertFalse(ComplaintAnswerDeadline::isOverdue(ReturnRequestKind::Withdrawal, ReturnRequestStatus::Submitted, new \DateTimeImmutable('2025-01-01 08:00:00+00:00'), new \DateTimeImmutable('2026-11-05 08:00:00+00:00')));
    }

    /**
     * @return iterable<string, array{string, ReturnRequestStatus, bool}>
     */
    public static function moments(): iterable
    {
        // Submitted on 5 November in Warsaw: the last day is the 19th, late from midnight of the 20th in Warsaw (23:00 UTC).
        yield 'the last minute of the last day' => ['2026-11-19 22:59:59+00:00', ReturnRequestStatus::Submitted, false];
        yield 'the first moment after it' => ['2026-11-19 23:00:00+00:00', ReturnRequestStatus::Submitted, true];
        yield 'a decided one is never late' => ['2026-12-19 23:00:00+00:00', ReturnRequestStatus::Rejected, false];
    }

    #[DataProvider('moments')]
    public function testAComplaintIsOverdueOnlyWhileItWaitsAfterItsLastDay(string $now, ReturnRequestStatus $status, bool $overdue): void
    {
        $submittedAt = new \DateTimeImmutable('2026-11-05 08:00:00+00:00');

        self::assertSame($overdue, ComplaintAnswerDeadline::isOverdue(ReturnRequestKind::Complaint, $status, $submittedAt, new \DateTimeImmutable($now)));
    }

    /**
     * The bound of a query agrees with isOverdue(): submitted before it means late at now.
     */
    public function testTheBoundOfAQueryIsTheStartOfTheDayOfTheLastLateSubmission(): void
    {
        $now = new \DateTimeImmutable('2026-11-19 23:00:00+00:00');
        $bound = ComplaintAnswerDeadline::overdueSubmittedBefore($now);

        self::assertSame('2026-11-06 00:00:00 Europe/Warsaw', $bound->format('Y-m-d H:i:s e'));
        self::assertTrue(ComplaintAnswerDeadline::isOverdue(ReturnRequestKind::Complaint, ReturnRequestStatus::Submitted, $bound->modify('-1 second'), $now));
        self::assertFalse(ComplaintAnswerDeadline::isOverdue(ReturnRequestKind::Complaint, ReturnRequestStatus::Submitted, $bound, $now));
    }

    /**
     * Days off move the last day, so the bound agrees with isOverdue() on every day (the last day grows with the day of
     * the receipt, so the two submissions around the bound decide it).
     */
    public function testTheBoundAgreesWithIsOverdueOnEveryDayOfSomeYears(): void
    {
        $now = new \DateTimeImmutable('2024-12-01 10:00:00+00:00');
        for ($i = 0; $i < 3 * 366; ++$i, $now = $now->modify('+1 day')) {
            foreach ([$now, $now->setTime(22, 59, 59)] as $moment) {
                $bound = ComplaintAnswerDeadline::overdueSubmittedBefore($moment);
                self::assertTrue(ComplaintAnswerDeadline::isOverdue(ReturnRequestKind::Complaint, ReturnRequestStatus::Submitted, $bound->modify('-1 second'), $moment), $moment->format(\DATE_ATOM));
                self::assertFalse(ComplaintAnswerDeadline::isOverdue(ReturnRequestKind::Complaint, ReturnRequestStatus::Submitted, $bound, $moment), $moment->format(\DATE_ATOM));
            }
        }
    }
}
