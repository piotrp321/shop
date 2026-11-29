<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Shared\Domain\BoundedCount;

final readonly class PriceList
{
    /**
     * @param list<PriceListItem> $items
     * @param string|null         $next     cursor of the next page, null on the last page
     * @param BoundedCount|null   $total    how many products match the filters; only on the first page, else null
     * @param bool                $degraded the products were read from the database because the search index could not answer
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public ?BoundedCount $total,
        public bool $degraded = false,
    ) {
    }
}
