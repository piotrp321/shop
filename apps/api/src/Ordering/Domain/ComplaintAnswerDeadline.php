<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * The term of the answer to a complaint (docs/features/post-sale/spec.md, R13; art. 7a of the consumer rights act): 14
 * days from the day the shop received it, the day of the receipt not counted (art. 111 § 2 of the civil code), so it
 * ends with the end of the 14th day after it in Europe/Warsaw. A request that is no complaint has no such term (the term
 * of the refund of a withdrawal is the one of the return). No shift for a holiday: the panel warns at the earliest end.
 */
final readonly class ComplaintAnswerDeadline
{
    private const string ZONE = 'Europe/Warsaw';
    private const int DAYS = 14;

    /**
     * The last day to answer (midnight in Europe/Warsaw at its start); null for a request that is no complaint.
     */
    public static function lastDayOf(ReturnRequestKind $kind, \DateTimeImmutable $submittedAt): ?\DateTimeImmutable
    {
        if (ReturnRequestKind::Complaint !== $kind) {
            return null;
        }

        return self::dayOf($submittedAt)->modify('+'.self::DAYS.' days');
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
     * The complaints submitted before this moment are past the term at $now: their last day ended (the same rule as
     * isOverdue(), as one bound of submittedAt for a query).
     */
    public static function overdueSubmittedBefore(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return self::dayOf($now)->modify('-'.self::DAYS.' days');
    }

    private static function dayOf(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTimezone(new \DateTimeZone(self::ZONE))->setTime(0, 0);
    }
}
