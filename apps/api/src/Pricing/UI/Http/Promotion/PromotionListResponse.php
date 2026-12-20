<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Pricing\Application\Query\PromotionList;
use App\Shared\UI\Http\BoundedCountResponse;

final readonly class PromotionListResponse
{
    /**
     * @param list<PromotionListItemResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public ?BoundedCountResponse $total,
    ) {
    }

    public static function of(PromotionList $list): self
    {
        return new self(array_map(PromotionListItemResponse::of(...), $list->items), $list->next, BoundedCountResponse::ofNullable($list->total));
    }
}
