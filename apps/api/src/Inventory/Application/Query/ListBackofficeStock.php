<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * One page of the stock list of the panel: products with their variants and the stock of each, sorted by name (by
 * default) or by the moment of the last change, then by id, or those at a stock level by their ids. The page size counts
 * products.
 */
final readonly class ListBackofficeStock
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE = 100;

    /**
     * @param string|null $term        a part of the product name, 2 to 100 characters
     * @param string|null $categoryId  a category id (UUID), including its subcategories
     * @param string|null $after       the `next` of the previous page
     * @param int         $perPage     1 to 100
     * @param string|null $sort        `name`, `-name`, `-updatedAt` or `updatedAt`; null for `name`
     * @param string|null $level       `out_of_stock` or `low_stock`: only the products with a variant at the level, by
     *                                 their ids; excludes the term, the category and the sort. The cursor is of the level.
     * @param string|null $productId   a product id (UUID): only that product (a draft too) with all its variants; excludes
     *                                 the term, the category, the level, the sort and the cursor
     * @param string|null $warehouseId a warehouse id (UUID): the variants carry their physical units in it and the
     *                                 units on their way to it; excludes the level (it is paged by the stock records of
     *                                 the variant, not of a warehouse)
     */
    public function __construct(
        public ?string $term,
        public ?string $categoryId,
        public ?string $after,
        public int $perPage,
        public ?string $sort = null,
        public ?string $level = null,
        public ?string $productId = null,
        public ?string $warehouseId = null,
    ) {
    }
}
