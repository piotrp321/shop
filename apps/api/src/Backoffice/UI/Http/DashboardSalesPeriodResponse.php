<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Port\PeriodFigures;

final readonly class DashboardSalesPeriodResponse
{
    public function __construct(
        public ?int $revenue,
        public ?int $orderCount,
        public ?int $averageOrderValue,
        public ?int $changeBasisPoints,
    ) {
    }

    public static function of(PeriodFigures $period): self
    {
        return new self($period->revenue, $period->orderCount, $period->averageOrderValue, $period->changeBasisPoints);
    }
}
