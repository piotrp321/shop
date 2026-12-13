<?php

declare(strict_types=1);

namespace App\Catalog\Application\Search;

use App\Catalog\Domain\Product\ProductStatus;

/**
 * A product as stored in the search index (a read model, never a source of business decisions). A draft has a
 * document too, a tombstone with its version that the queries of the store never match (decision A3).
 */
final readonly class ProductDocument
{
    /**
     * @param int                                      $publicId             catalog_product.public_id: the address of the store page and the slug, worked out
     *                                                                       from the name when the document is read, never stored
     * @param string                                   $mainCategoryPath     the ids of the main category's path from the root to the category inclusive,
     *                                                                       joined with "/": the sort key of the index (spec M3)
     * @param list<string>                             $categoryIds          every category of the product, the main one first
     * @param list<string>                             $categoryAncestorIds  the product's categories and all their ancestors, without duplicates
     * @param array{key: string, alt: string}|null     $mainImage
     * @param list<string>                             $categoryNames        the names of the product's categories and all their ancestors
     * @param list<VariantDocument>                    $variants             in Catalog's order
     * @param int|null                                 $fromGross            the "from" price of the offer in grosze, null without a purchasable variant
     * @param int                                      $updatedAt            catalog_product.updated_at in microseconds since the epoch, the sort of the admin
     *                                                                       list; 0 for a document read from an index built before the field existed
     * @param int                                      $productVersion       catalog_product.version: rises with every write of the product, so a document with a
     *                                                                       version not lower than that of a write contains it; 0 as for $updatedAt
     * @param int|null                                 $publishedAt          the first publication in microseconds since the epoch, the sort "newest"; null
     *                                                                       for a product never published
     * @param string|null                              $brand                the brand as in Catalog, null without one
     * @param list<array{name: string, value: string}> $filterableParameters the parameters on the global list of filterable parameters,
     *                                                                       written as tokens and never read back
     * @param string                                   $code                 the code of the product, the code of its id when it is stored without one (K3);
     *                                                                       found by the search of the panel's product list, written and never read back here
     * @param string                                   $mainCategoryName     the name of the main category, shown by the panel's product list
     * @param list<string>                             $skus                 the SKUs of the variants, found by the search of the panel's product list; never
     *                                                                       in the _source
     */
    public function __construct(
        public string $id,
        public int $version,
        public string $name,
        public int $publicId,
        public string $shortDescription,
        public string $mainCategoryId,
        public string $mainCategoryPath,
        public array $categoryIds,
        public array $categoryAncestorIds,
        public ?array $mainImage,
        public array $categoryNames,
        public array $variants,
        public ?int $fromGross,
        public ProductStatus $status,
        public int $updatedAt = 0,
        public int $productVersion = 0,
        public ?int $publishedAt = null,
        public ?ProductRatingFacts $rating = null,
        public ?string $brand = null,
        public array $filterableParameters = [],
        public string $code = '',
        public string $mainCategoryName = '',
        public array $skus = [],
    ) {
    }
}
