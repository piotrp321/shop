<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\Dashboard;

final readonly class DashboardResponse
{
    public function __construct(
        public ?DashboardCatalogResponse $catalog,
        public DashboardQueuesResponse $queues,
        public ?DashboardSalesResponse $sales,
    ) {
    }

    public static function of(Dashboard $dashboard): self
    {
        return new self(
            null === $dashboard->catalog ? null : DashboardCatalogResponse::of($dashboard->catalog),
            DashboardQueuesResponse::of($dashboard->queues),
            DashboardSalesResponse::ofNullable($dashboard->sales),
        );
    }
}
