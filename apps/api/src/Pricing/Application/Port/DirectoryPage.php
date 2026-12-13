<?php

declare(strict_types=1);

namespace App\Pricing\Application\Port;

use App\Pricing\Domain\Price\ProductId;
use App\Shared\Domain\BoundedCount;

final readonly class DirectoryPage
{
    /**
     * @param list<ProductId>   $items    the products of the page in its order
     * @param string|null       $next     cursor of the next page, null on the last page
     * @param BoundedCount|null $total    how many products match the filters; only on the first page, else null
     * @param bool              $degraded the page was read from the database because the search index could not answer
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public ?BoundedCount $total = null,
        public bool $degraded = false,
    ) {
    }
}
