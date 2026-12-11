<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReportPointValues;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The values of the chart in one bucket, amounts in grosze.', required: ['gross', 'net', 'orderCount', 'quantity'])]
final readonly class SalesReportValuesResponse
{
    public function __construct(
        #[OA\Property(minimum: 0)]
        public int $gross,
        #[OA\Property(minimum: 0)]
        public int $net,
        #[OA\Property(minimum: 0)]
        public int $orderCount,
        #[OA\Property(minimum: 0)]
        public int $quantity,
    ) {
    }

    public static function of(SalesReportPointValues $values): self
    {
        return new self($values->gross, $values->net, $values->orderCount, $values->quantity);
    }
}
