<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The published products of the given variants as the tiles of a listing, in the order of the variants (the first
 * variant of a product decides). Read from the database, never from the search index: the caller names the variants,
 * the catalog only says which of them are on sale and how they look.
 */
final readonly class ListPromotedProducts
{
    public const int MAX_LIMIT = 48;

    /**
     * @param list<string> $variantIds variant UUIDs
     * @param positive-int $limit
     */
    public function __construct(public array $variantIds, public int $limit = 8)
    {
    }
}
