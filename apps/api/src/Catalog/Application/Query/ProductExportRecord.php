<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * A product as the export of products writes it ({@see GetProductExportRecords}).
 */
final readonly class ProductExportRecord
{
    /**
     * @param string                     $status               `draft` or `published`
     * @param string                     $mainCategory         the slug path of the main category, e.g. `odziez/koszulki`
     * @param list<string>               $additionalCategories the slug paths of the additional categories, sorted
     * @param list<ProductParameterView> $parameters           in their order
     * @param list<string>               $variantAxes          in their order (0 to 2)
     * @param list<ProductExportVariant> $variants             in their position order; none for a product without variants
     * @param int                        $version              the version of the product this record was read at
     */
    public function __construct(
        public string $id,
        public string $code,
        public string $slug,
        public string $name,
        public string $brand,
        public string $shortDescription,
        public string $description,
        public string $status,
        public string $taxClass,
        public string $mainCategory,
        public array $additionalCategories,
        public array $parameters,
        public array $variantAxes,
        public array $variants,
        public int $version,
    ) {
    }
}
