<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

final readonly class StockExportPage
{
    /**
     * @param list<StockListItem>  $items
     * @param array<string, mixed> $cursor JSON-safe; also on the last page, which holds the snapshot until it is released
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
