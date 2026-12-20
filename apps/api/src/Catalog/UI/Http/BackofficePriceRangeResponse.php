<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\BackofficePriceRange;

final readonly class BackofficePriceRangeResponse
{
    public function __construct(
        public int $from,
        public int $to,
    ) {
    }

    public static function ofNullable(?BackofficePriceRange $price): ?self
    {
        return null === $price ? null : new self($price->from, $price->to);
    }
}
