<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * A page of the export of the promotion list: its promotions as items of the list, the cursor after them (the cursor it
 * was read after when it is empty) and whether the promotions ended.
 */
final readonly class PromotionExportPage
{
    /**
     * @param list<PromotionListItem> $items
     * @param array<string, mixed>    $cursor
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
