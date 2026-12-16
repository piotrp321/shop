<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The tiles (ProductListItem) of 1 to 48 published products by their ids, read from the database (the favourites of
 * a customer, docs/features/wishlist/spec.md); a product that does not exist or is a draft is left out. Answers
 * list<ProductListItem> in the order of the request.
 */
final readonly class GetProductTiles
{
    public const int MAX_PRODUCTS = 48;

    /**
     * @param list<string> $productIds product UUIDs
     */
    public function __construct(public array $productIds)
    {
    }
}
