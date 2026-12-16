<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The change of every metric of the report against the period before, in basis points (+12,5% is 1250), rounded half
 * away from zero; null when the value before is 0 or there is no value (an average without orders), as on the
 * dashboard (PeriodSales).
 */
final readonly class SalesReportChange
{
    public function __construct(
        public ?int $orderCount,
        public ?int $quantity,
        public ?int $net,
        public ?int $gross,
        public ?int $averageOrderGross,
        public ?int $refundNet,
        public ?int $refundGross,
        public ?int $netAfterRefunds,
        public ?int $grossAfterRefunds,
    ) {
    }

    public static function between(SalesReportTotals $current, SalesReportTotals $previous): self
    {
        return new self(
            self::change($current->orderCount, $previous->orderCount),
            self::change($current->quantity, $previous->quantity),
            self::change($current->net, $previous->net),
            self::change($current->gross, $previous->gross),
            null === $current->averageOrderGross ? null : self::change($current->averageOrderGross, $previous->averageOrderGross),
            self::change($current->refundNet, $previous->refundNet),
            self::change($current->refundGross, $previous->refundGross),
            self::change($current->netAfterRefunds, $previous->netAfterRefunds),
            self::change($current->grossAfterRefunds, $previous->grossAfterRefunds),
        );
    }

    /**
     * Against the absolute value before, so a smaller loss is a rise.
     */
    private static function change(int $current, ?int $previous): ?int
    {
        if (null === $previous || 0 === $previous) {
            return null;
        }

        return PeriodSales::rounded(($current - $previous) * 10_000, abs($previous));
    }
}
