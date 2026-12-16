<?php

declare(strict_types=1);

namespace App\Catalog\Application\Search;

use App\Catalog\Domain\Product\ProductStatus;

/**
 * Read-only view of a product with everything the search index needs, so the index never hydrates aggregates. Drafts
 * are read too: their documents stay in the index with their status (decision A3).
 */
final readonly class ProductSearchSnapshot
{
    /**
     * @param list<string>                                  $additionalCategoryIds sorted ascending
     * @param list<list<string>>                            $categoryPaths         the main category's path first, then the additional categories' paths
     *                                                                             in the order of $additionalCategoryIds; each path lists category ids
     *                                                                             from the root to the category inclusive
     * @param array{key: string, alt: string}|null          $mainImage             the first image, null when the product has none
     * @param list<string>                                  $categoryNames         the names of the product's categories and all their ancestors,
     *                                                                             one per category, ordered by their path
     * @param list<string>                                  $variantAxes           the names of the product's axes, in order (none for a default variant)
     * @param list<array{id: string, values: list<string>}> $variants              in position order; the values in the order of the axes
     * @param int                                           $updatedAt             catalog_product.updated_at in microseconds since the epoch
     * @param int                                           $productVersion        catalog_product.version, read from the same row
     * @param string                                        $brand                 catalog_product.brand, empty without a brand
     * @param list<array{name: string, value: string}>      $filterableParameters  the parameters of the product whose name is on the global list
     *                                                                             of filterable parameters, in presentation order, each with the
     *                                                                             name of the list (spec es-index, D3)
     * @param string|null                                   $code                  catalog_product.code, null for a product stored without one
     * @param string                                        $mainCategoryName      the name of the main category
     * @param list<string>                                  $skus                  the SKUs of the variants that have one, in position order
     */
    public function __construct(
        public string $id,
        public string $name,
        public int $publicId,
        public string $shortDescription,
        public string $mainCategoryId,
        public array $additionalCategoryIds,
        public array $categoryPaths,
        public ?array $mainImage,
        public array $categoryNames,
        public array $variantAxes,
        public array $variants,
        public ProductStatus $status,
        public int $updatedAt,
        public int $productVersion,
        public ?int $firstPublishedAt = null,
        public string $brand = '',
        public array $filterableParameters = [],
        public ?string $code = null,
        public string $mainCategoryName = '',
        public array $skus = [],
    ) {
    }
}
