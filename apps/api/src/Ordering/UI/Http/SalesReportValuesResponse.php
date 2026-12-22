<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReportPointValues;

final readonly class SalesReportValuesResponse
{
    public function __construct(
        public int $gross,
        public int $net,
        public int $orderCount,
        public int $quantity,
    ) {
    }

    public static function of(SalesReportPointValues $values): self
    {
        return new self($values->gross, $values->net, $values->orderCount, $values->quantity);
    }
}
