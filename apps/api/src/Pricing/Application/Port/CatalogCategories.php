<?php

declare(strict_types=1);

namespace App\Pricing\Application\Port;

use App\Pricing\Domain\Price\ProductId;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\CategoryId;
use App\Pricing\Domain\Promotion\CategoryMembership;

/**
 * What Pricing asks Catalog about categories for the promotions of a category (decisions R1, R7).
 */
interface CatalogCategories
{
    public const int MAX_VARIANTS = 4800;

    /**
     * The product of each variant and the categories that hold it now, with all their ancestors. A variant Catalog
     * does not know is absent.
     *
     * When $products names the product of every variant (the caller has it from Catalog, as the offers of the store
     * list do), Catalog is asked for the categories of those products and not for the variants, which saves a random
     * read of every variant; a product Catalog does not know leaves its variants absent. Otherwise the variants are
     * read, and $products is not used.
     *
     * @param list<VariantId>          $variantIds at most MAX_VARIANTS
     * @param array<string, ProductId> $products   the product of each variant, by variant id
     *
     * @return array<string, array{productId: string, categoryIds: list<string>}> by variant id
     */
    public function ofVariants(array $variantIds, array $products = []): array;

    /**
     * The categories of the products now and the journal of their changes and of the tree since the moment.
     *
     * @param list<string> $productIds
     */
    public function membershipSince(array $productIds, \DateTimeImmutable $since): CategoryMembership;

    /**
     * The ids of the categories by their slug paths (the demo promotions of a category); a path without a category is absent.
     *
     * @param list<string> $slugPaths
     *
     * @return array<string, string> by slug path
     */
    public function idsBySlugPath(array $slugPaths): array;

    /**
     * The names of the categories Catalog knows, by id.
     *
     * @param list<CategoryId> $categoryIds
     *
     * @return array<string, string>
     */
    public function namesOf(array $categoryIds): array;
}
