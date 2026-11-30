<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockList;
use App\Shared\UI\Http\BoundedCountResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A page of the stock list.', required: ['items', 'next', 'total', 'degraded'])]
final readonly class StockListResponse
{
    /**
     * @param list<StockListItemResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: StockListItemResponse::class)))]
        public array $items,
        #[OA\Property(description: 'Opaque cursor of the next page (send it as `after`), null on the last page.', nullable: true, example: 'eyJuIjoiQmlkb24iLCJpIjoiMDE5MmYwYzQtN2MxYS03YzRlLTlhNmUtM2YxZDJiNGM1YTYwIn0')]
        public ?string $next,
        #[OA\Property(
            description: 'How many products match the filters, up to 10 000; on the first page (no `after`) only, null on the next ones.',
            nullable: true,
            allOf: [new OA\Schema(ref: new Model(type: BoundedCountResponse::class))],
        )]
        public ?BoundedCountResponse $total,
        #[OA\Property(description: 'The products were read from the database because the search index could not answer: the order and the filters are the same, but it is slower and may miss the changes the index has not seen yet.')]
        public bool $degraded,
    ) {
    }

    public static function of(StockList $list): self
    {
        return new self(array_map(StockListItemResponse::of(...), $list->items), $list->next, BoundedCountResponse::ofNullable($list->total), $list->degraded);
    }
}
