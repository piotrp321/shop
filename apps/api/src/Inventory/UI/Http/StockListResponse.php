<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockList;
use App\Shared\UI\Http\BoundedCountResponse;

final readonly class StockListResponse
{
    /**
     * @param list<StockListItemResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public ?BoundedCountResponse $total,
        public bool $degraded,
    ) {
    }

    public static function of(StockList $list): self
    {
        return new self(array_map(StockListItemResponse::of(...), $list->items), $list->next, BoundedCountResponse::ofNullable($list->total), $list->degraded);
    }
}
