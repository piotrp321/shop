<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

/**
 * A page of the published reviews of a product for the store, the latest published first.
 */
final readonly class GetProductReviews
{
    public const int PER_PAGE = 10;
    /** The deepest page: the store offers no further one (bounded offset and keys of the cache). */
    public const int MAX_PAGE = 100;

    public function __construct(public string $productId, public int $page = 1)
    {
    }
}
