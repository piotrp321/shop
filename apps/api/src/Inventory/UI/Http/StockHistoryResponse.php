<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockHistoryPage;

final readonly class StockHistoryResponse
{
    /**
     * @param list<StockHistoryItemResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
    ) {
    }

    public static function of(StockHistoryPage $page): self
    {
        return new self(array_map(StockHistoryItemResponse::of(...), $page->items), $page->next);
    }
}
