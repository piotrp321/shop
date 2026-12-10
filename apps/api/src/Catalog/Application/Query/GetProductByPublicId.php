<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The page of one published product for the store, found by its public number; the answer is ProductDetails or null
 * (also for a draft).
 */
final readonly class GetProductByPublicId
{
    public function __construct(public int $publicId)
    {
    }
}
