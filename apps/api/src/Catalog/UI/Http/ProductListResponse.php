<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\BackofficeProductList;
use App\Shared\UI\Http\BoundedCountResponse;

final readonly class ProductListResponse
{
    /**
     * @param list<ProductListItemResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public ?BoundedCountResponse $total,
        public bool $degraded,
    ) {
    }

    public static function of(BackofficeProductList $list): self
    {
        return new self(array_map(ProductListItemResponse::of(...), $list->items), $list->next, BoundedCountResponse::ofNullable($list->total), $list->degraded);
    }
}
