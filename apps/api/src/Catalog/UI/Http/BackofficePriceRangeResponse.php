<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\BackofficePriceRange;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The gross prices of the variants that can be bought now, in grosze (the price of a promotion when one runs).', required: ['from', 'to'])]
final readonly class BackofficePriceRangeResponse
{
    public function __construct(
        #[OA\Property(description: 'The lowest one: the "from" price of the store.', minimum: 0, example: 19900)]
        public int $from,
        #[OA\Property(description: 'The highest one; equal to `from` when every buyable variant costs the same.', minimum: 0, example: 24900)]
        public int $to,
    ) {
    }

    public static function ofNullable(?BackofficePriceRange $price): ?self
    {
        return null === $price ? null : new self($price->from, $price->to);
    }
}
