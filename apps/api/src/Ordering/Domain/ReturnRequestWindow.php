<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * When a customer may submit a request themselves (docs/features/post-sale/spec.md, D3): only for a delivered order, a
 * withdrawal until 14 days after the delivery and a complaint until 24 months after it, both until the end of that day
 * in Europe/Warsaw. Staff is not bound by it.
 */
final readonly class ReturnRequestWindow
{
    private const string ZONE = 'Europe/Warsaw';
    private const int WITHDRAWAL_DAYS = 14;
    private const int COMPLAINT_MONTHS = 24;

    /**
     * @param \DateTimeImmutable $withdrawalUntil the last day of a withdrawal (midnight in Europe/Warsaw)
     * @param \DateTimeImmutable $complaintUntil  the last day of a complaint (midnight in Europe/Warsaw)
     */
    private function __construct(
        public \DateTimeImmutable $withdrawalUntil,
        public \DateTimeImmutable $complaintUntil,
    ) {
    }

    /**
     * The window of a delivered order; null for an order that is not delivered (now or any more).
     */
    public static function of(Order $order): ?self
    {
        $deliveredAt = $order->deliveredAt();
        if (OrderStatus::Delivered !== $order->status() || null === $deliveredAt) {
            return null;
        }
        $day = $deliveredAt->setTimezone(new \DateTimeZone(self::ZONE))->setTime(0, 0);

        return new self($day->modify('+'.self::WITHDRAWAL_DAYS.' days'), self::monthsLater($day, self::COMPLAINT_MONTHS));
    }

    public function allows(ReturnRequestKind $kind, \DateTimeImmutable $now): bool
    {
        $lastDay = ReturnRequestKind::Withdrawal === $kind ? $this->withdrawalUntil : $this->complaintUntil;

        return $now < $lastDay->modify('+1 day');
    }

    /**
     * The kinds a customer may submit at the moment.
     *
     * @return list<ReturnRequestKind>
     */
    public function kinds(\DateTimeImmutable $now): array
    {
        return array_values(array_filter(ReturnRequestKind::cases(), fn (ReturnRequestKind $kind): bool => $this->allows($kind, $now)));
    }

    /**
     * The same day of the month $months later, or the last day of that month when it has no such day (29 February).
     */
    private static function monthsLater(\DateTimeImmutable $day, int $months): \DateTimeImmutable
    {
        $first = $day->modify('first day of this month')->modify('+'.$months.' months');
        $lastOfMonth = (int) $first->format('t');

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min((int) $day->format('j'), $lastOfMonth));
    }
}
