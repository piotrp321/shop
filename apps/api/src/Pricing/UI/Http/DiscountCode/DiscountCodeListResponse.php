<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\DiscountCode;

use App\Pricing\Application\Query\DiscountCodeList;
use App\Shared\UI\Http\BoundedCountResponse;

final readonly class DiscountCodeListResponse
{
    /**
     * @param list<DiscountCodeResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public ?BoundedCountResponse $total,
    ) {
    }

    public static function of(DiscountCodeList $list): self
    {
        return new self(array_map(DiscountCodeResponse::of(...), $list->items), $list->next, BoundedCountResponse::ofNullable($list->total));
    }
}
