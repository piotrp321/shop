<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\BackofficeCustomerList;
use App\Shared\UI\Http\BoundedCountResponse;

final readonly class BackofficeCustomerListResponse
{
    /**
     * @param list<BackofficeCustomerListItemResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?BoundedCountResponse $total,
    ) {
    }

    public static function of(BackofficeCustomerList $list): self
    {
        return new self(array_map(BackofficeCustomerListItemResponse::of(...), $list->items), $list->nextCursor, BoundedCountResponse::ofNullable($list->total));
    }
}
