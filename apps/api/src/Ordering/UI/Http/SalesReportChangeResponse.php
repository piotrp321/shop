<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReportChange;

final readonly class SalesReportChangeResponse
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

    public static function of(SalesReportChange $change): self
    {
        return new self($change->orderCount, $change->quantity, $change->net, $change->gross, $change->averageOrderGross, $change->refundNet, $change->refundGross, $change->netAfterRefunds, $change->grossAfterRefunds);
    }
}
