<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * Whether the search index has the product at the given version or a later one: the version a command of the panel
 * answered with after it changed the product.
 */
final readonly class GetProductSearchStatus
{
    /**
     * @param int $version at least 1
     */
    public function __construct(public string $productId, public int $version)
    {
    }
}
