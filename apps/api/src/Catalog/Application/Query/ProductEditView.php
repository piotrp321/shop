<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * A product as the edit form of the panel needs it, with the version a save is based on.
 */
final readonly class ProductEditView
{
    /**
     * @param string                     $status                `draft` or `published`
     * @param string                     $slug                  worked out from the name, for the address of the store page `/p<publicId>-<slug>`
     * @param list<ProductParameterView> $parameters            in presentation order
     * @param list<string>               $additionalCategoryIds
     * @param list<ProductEditImage>     $images                in position order, previews in the `thumbnail` size
     * @param list<string>               $variantAxes
     * @param list<ProductEditVariant>   $variants              in presentation order
     */
    public function __construct(
        public string $id,
        public string $code,
        public int $version,
        public string $status,
        public ?\DateTimeImmutable $firstPublishedAt,
        public string $name,
        public int $publicId,
        public string $slug,
        public string $shortDescription,
        public string $brand,
        public string $description,
        public array $parameters,
        public string $mainCategoryId,
        public array $additionalCategoryIds,
        public string $taxClass,
        public array $images,
        public array $variantAxes,
        public array $variants,
        public \DateTimeImmutable $updatedAt,
        /** The published ratings; null without any. */
        public ?ProductRatingView $rating = null,
        /** The prices of the variants that can be bought now, by the rule of the list; null without one. */
        public ?BackofficePriceRange $price = null,
        /** A variant can be bought now (the rule of the list). */
        public bool $purchasable = false,
    ) {
    }
}
