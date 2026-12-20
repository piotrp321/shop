<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Port\SalesFigures;

final readonly class DashboardSalesResponse
{
    public function __construct(
        public string $dataUntil,
        public string $currency,
        public DashboardSalesPeriodResponse $today,
        public DashboardSalesPeriodResponse $last7Days,
        public DashboardSalesPeriodResponse $last30Days,
    ) {
    }

    public static function ofNullable(?SalesFigures $sales): ?self
    {
        if (null === $sales) {
            return null;
        }

        return new self(
            $sales->dataUntil->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            $sales->currency,
            DashboardSalesPeriodResponse::of($sales->today),
            DashboardSalesPeriodResponse::of($sales->last7Days),
            DashboardSalesPeriodResponse::of($sales->last30Days),
        );
    }
}
