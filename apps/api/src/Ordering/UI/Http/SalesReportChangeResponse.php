<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReportChange;
use OpenApi\Attributes as OA;

#[OA\Schema(
    description: 'The change of every metric against the period before, in basis points (+12,5% is 1250), rounded half away from zero; null when the value before is 0 or there is no value.',
    required: ['orderCount', 'quantity', 'net', 'gross', 'averageOrderGross', 'refundNet', 'refundGross', 'netAfterRefunds', 'grossAfterRefunds'],
)]
final readonly class SalesReportChangeResponse
{
    public function __construct(
        #[OA\Property(nullable: true)]
        public ?int $orderCount,
        #[OA\Property(nullable: true)]
        public ?int $quantity,
        #[OA\Property(nullable: true)]
        public ?int $net,
        #[OA\Property(nullable: true)]
        public ?int $gross,
        #[OA\Property(nullable: true)]
        public ?int $averageOrderGross,
        #[OA\Property(nullable: true)]
        public ?int $refundNet,
        #[OA\Property(nullable: true)]
        public ?int $refundGross,
        #[OA\Property(nullable: true)]
        public ?int $netAfterRefunds,
        #[OA\Property(nullable: true)]
        public ?int $grossAfterRefunds,
    ) {
    }

    public static function of(SalesReportChange $change): self
    {
        return new self($change->orderCount, $change->quantity, $change->net, $change->gross, $change->averageOrderGross, $change->refundNet, $change->refundGross, $change->netAfterRefunds, $change->grossAfterRefunds);
    }
}
