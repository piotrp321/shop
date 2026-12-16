<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The product of each variant and every category that holds it now: its main and additional categories with all
 * their ancestors (a promotion of a category covers its subcategories, docs/features/promotions/spec.md, R1). For
 * Pricing, at the moment of a price; a variant Catalog does not know is absent.
 */
final readonly class GetVariantCategories
{
    public const int MAX_VARIANTS = 4800;

    /**
     * @param list<string> $variantIds validated UUIDs, at most MAX_VARIANTS
     */
    public function __construct(public array $variantIds)
    {
    }
}
