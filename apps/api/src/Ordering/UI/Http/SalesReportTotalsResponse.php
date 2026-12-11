<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReportTotals;
use OpenApi\Attributes as OA;

#[OA\Schema(
    description: 'The metrics of one period, amounts in grosze. The sales are the goods after the discounts without the delivery, by the moment of the payment; the refunds are the goods part of the refunds completed in the period.',
    required: ['orderCount', 'quantity', 'net', 'gross', 'averageOrderGross', 'refundNet', 'refundGross', 'netAfterRefunds', 'grossAfterRefunds'],
)]
final readonly class SalesReportTotalsResponse
{
    public function __construct(
        #[OA\Property(description: 'The orders paid.', minimum: 0)]
        public int $orderCount,
        #[OA\Property(description: 'The pieces of the orders paid.', minimum: 0)]
        public int $quantity,
        #[OA\Property(minimum: 0)]
        public int $net,
        #[OA\Property(minimum: 0)]
        public int $gross,
        #[OA\Property(description: 'The gross per order, rounded half away from zero; null without orders.', nullable: true)]
        public ?int $averageOrderGross,
        #[OA\Property(minimum: 0)]
        public int $refundNet,
        #[OA\Property(minimum: 0)]
        public int $refundGross,
        #[OA\Property(description: 'The net minus the net of the refunds (may be negative).')]
        public int $netAfterRefunds,
        #[OA\Property(description: 'The gross minus the gross of the refunds (may be negative).')]
        public int $grossAfterRefunds,
    ) {
    }

    public static function of(SalesReportTotals $totals): self
    {
        return new self($totals->orderCount, $totals->quantity, $totals->net, $totals->gross, $totals->averageOrderGross, $totals->refundNet, $totals->refundGross, $totals->netAfterRefunds, $totals->grossAfterRefunds);
    }
}
