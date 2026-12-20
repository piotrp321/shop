<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ProductEditView;

final readonly class ProductEditViewResponse
{
    /**
     * @param list<ProductParameterResponse>   $parameters
     * @param list<string>                     $additionalCategoryIds
     * @param list<ProductEditImageResponse>   $images
     * @param list<string>                     $variantAxes
     * @param list<ProductEditVariantResponse> $variants
     */
    public function __construct(
        public string $id,
        public string $code,
        public int $version,
        public string $status,
        public ?string $firstPublishedAt,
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
        public string $updatedAt,
        public ?BackofficeRatingResponse $rating,
        public ?BackofficePriceRangeResponse $price,
        public bool $purchasable,
    ) {
    }

    public static function of(ProductEditView $view): self
    {
        return new self(
            $view->id,
            $view->code,
            $view->version,
            $view->status,
            $view->firstPublishedAt?->format(\DATE_ATOM),
            $view->name,
            $view->publicId,
            $view->slug,
            $view->shortDescription,
            $view->brand,
            $view->description,
            array_map(ProductParameterResponse::of(...), $view->parameters),
            $view->mainCategoryId,
            $view->additionalCategoryIds,
            $view->taxClass,
            array_map(ProductEditImageResponse::of(...), $view->images),
            $view->variantAxes,
            array_map(ProductEditVariantResponse::of(...), $view->variants),
            $view->updatedAt->format(\DATE_ATOM),
            BackofficeRatingResponse::ofNullable($view->rating),
            BackofficePriceRangeResponse::ofNullable($view->price),
            $view->purchasable,
        );
    }
}
