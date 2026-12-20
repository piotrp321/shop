<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http;

use App\Pricing\Application\Query\PriceList;
use App\Shared\UI\Http\BoundedCountResponse;

final readonly class PriceListResponse
{
    /**
     * @param list<PriceListItemResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public ?BoundedCountResponse $total,
        public bool $degraded,
    ) {
    }

    public static function of(PriceList $list): self
    {
        return new self(array_map(PriceListItemResponse::of(...), $list->items), $list->next, BoundedCountResponse::ofNullable($list->total), $list->degraded);
    }
}
