<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * Every category that holds each product now: its main and additional categories with all their ancestors, as
 * GetVariantCategories gives them, for a caller that already has the products of its variants from Catalog (the offers
 * of the store list), so the variants are not read again. For Pricing, at the moment of a price; a product Catalog
 * does not know is absent.
 */
final readonly class GetProductCategories
{
    public const int MAX_PRODUCTS = 4800;

    /**
     * @param list<string> $productIds UUIDs, at most MAX_PRODUCTS
     */
    public function __construct(public array $productIds)
    {
    }
}
