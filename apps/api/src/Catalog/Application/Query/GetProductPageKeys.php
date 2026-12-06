<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * What names the cached store pages of products (docs/features/frontend-cache/spec.md, F5–F7): the slug of the
 * product page and every category whose listing shows the product (its categories and their ancestors). Drafts
 * included, so that an unpublished product drops its pages too.
 */
final readonly class GetProductPageKeys
{
    public const int MAX_PRODUCTS = 1000;

    /**
     * @param list<string> $productIds
     */
    public function __construct(public array $productIds)
    {
    }
}
