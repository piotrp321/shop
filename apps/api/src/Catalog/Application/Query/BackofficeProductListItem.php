<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * One row of the product list of the panel.
 */
final readonly class BackofficeProductListItem
{
    /**
     * @param string $slug   worked out from the name, for the address of the store page `/p<publicId>-<slug>`
     * @param string $status `draft` or `published`
     */
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public int $publicId,
        public string $slug,
        public string $status,
        public ProductCategoryRef $mainCategory,
        public int $variantCount,
        public ?ImageView $image,
        public \DateTimeImmutable $updatedAt,
    ) {
    }
}
