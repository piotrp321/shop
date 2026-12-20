<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockTransferPage;
use App\Inventory\Application\Query\StockTransferSummary;

final readonly class StockTransferListResponse
{
    /**
     * @param list<StockTransferSummaryResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
    ) {
    }

    public static function of(StockTransferPage $page): self
    {
        return new self(array_map(static fn (StockTransferSummary $transfer): StockTransferSummaryResponse => StockTransferSummaryResponse::of($transfer), $page->items), $page->next);
    }
}
