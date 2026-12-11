<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * The ids of the variants in the promotions active now, the newest promotion first (at most `$limit`, distinct): the
 * input of the home page section of the products on promotion.
 */
final readonly class ListPromotedVariantIds
{
    public const int MAX_LIMIT = 200;

    /**
     * @param positive-int $limit
     */
    public function __construct(public int $limit = self::MAX_LIMIT)
    {
    }
}
