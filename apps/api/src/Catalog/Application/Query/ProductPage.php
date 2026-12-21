<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

final readonly class ProductPage
{
    /**
     * @param list<ProductListItem> $items
     * @param int|null              $total     all products matching the filter, not only this page; null when the page was read without the count
     * @param int|null              $pageCount the pages of `perPage` products a client can read: 0 without results, and not
     *                                         more than the search can reach even when `total` is larger; null without the count
     */
    public function __construct(
        public array $items,
        public int $page,
        public int $perPage,
        public ?int $total,
        public ?int $pageCount,
    ) {
    }
}
