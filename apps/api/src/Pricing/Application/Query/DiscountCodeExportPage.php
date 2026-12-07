<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * A page of the export of the discount code list: its codes as items of the list, the cursor after them (the cursor it
 * was read after when it is empty) and whether the codes ended.
 */
final readonly class DiscountCodeExportPage
{
    /**
     * @param list<DiscountCodeView> $items
     * @param array<string, mixed>   $cursor
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
