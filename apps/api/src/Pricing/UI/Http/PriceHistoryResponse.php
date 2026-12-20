<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http;

use App\Pricing\Application\Query\PriceHistoryPage;

final readonly class PriceHistoryResponse
{
    /**
     * @param list<PriceHistoryItemResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
    ) {
    }

    public static function of(PriceHistoryPage $page): self
    {
        return new self(array_map(PriceHistoryItemResponse::of(...), $page->items), $page->next);
    }
}
