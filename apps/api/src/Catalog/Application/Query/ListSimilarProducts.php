<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The similar products of the product page (docs/features/search-completeness/spec.md, Z9, D6).
 */
final readonly class ListSimilarProducts
{
    public const int LIMIT = 8;

    public function __construct(public int $publicId)
    {
    }
}
