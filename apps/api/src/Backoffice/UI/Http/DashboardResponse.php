<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\Dashboard;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'What the admin dashboard shows.', required: ['catalog', 'queues', 'sales'])]
final readonly class DashboardResponse
{
    public function __construct(
        #[OA\Property(
            description: 'Null unless the staff member has `catalog.products.view`.',
            nullable: true,
            allOf: [new OA\Schema(ref: new Model(type: DashboardCatalogResponse::class))],
        )]
        public ?DashboardCatalogResponse $catalog,
        #[OA\Property(ref: new Model(type: DashboardQueuesResponse::class))]
        public DashboardQueuesResponse $queues,
        #[OA\Property(
            description: 'Null unless the staff member has `reports.sales.view`.',
            nullable: true,
            allOf: [new OA\Schema(ref: new Model(type: DashboardSalesResponse::class))],
        )]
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
