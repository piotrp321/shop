<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\QueuesSection;
use App\Shared\UI\Http\BoundedCountResponse;

final readonly class DashboardQueuesResponse
{
    public function __construct(
        public ?BoundedCountResponse $paidToShip,
        public ?BoundedCountResponse $awaitingPayment,
        public ?BoundedCountResponse $pendingRefunds,
        public ?BoundedCountResponse $overdueRefunds,
        public ?BoundedCountResponse $outOfStockVariants,
        public ?BoundedCountResponse $lowStockVariants,
        public ?BoundedCountResponse $productsWithoutImages,
        public ?BoundedCountResponse $paymentRefunds,
        public ?BoundedCountResponse $pendingReviews,
        public ?BoundedCountResponse $rejectedInKsef,
        public ?BoundedCountResponse $returnRequests,
        public ?BoundedCountResponse $overdueComplaints,
    ) {
    }

    public static function of(QueuesSection $queues): self
    {
        return new self(
            BoundedCountResponse::ofNullable($queues->paidToShip),
            BoundedCountResponse::ofNullable($queues->awaitingPayment),
            BoundedCountResponse::ofNullable($queues->pendingRefunds),
            BoundedCountResponse::ofNullable($queues->overdueRefunds),
            BoundedCountResponse::ofNullable($queues->outOfStockVariants),
            BoundedCountResponse::ofNullable($queues->lowStockVariants),
            BoundedCountResponse::ofNullable($queues->productsWithoutImages),
            BoundedCountResponse::ofNullable($queues->paymentRefunds),
            BoundedCountResponse::ofNullable($queues->pendingReviews),
            BoundedCountResponse::ofNullable($queues->rejectedInKsef),
            BoundedCountResponse::ofNullable($queues->returnRequests),
            BoundedCountResponse::ofNullable($queues->overdueComplaints),
        );
    }
}
