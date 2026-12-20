<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\BackofficeProductListItem;

final readonly class ProductListItemResponse
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public int $publicId,
        public string $slug,
        public string $status,
        public ProductCategoryResponse $mainCategory,
        public int $variantCount,
        public ?ImageViewResponse $image,
        public string $updatedAt,
        public ?string $brand,
        public ?string $publishedAt,
        public ?BackofficePriceRangeResponse $price,
        public bool $purchasable,
        public ?BackofficeRatingResponse $rating,
    ) {
    }

    public static function of(BackofficeProductListItem $item): self
    {
        return new self(
            $item->id,
            $item->code,
            $item->name,
            $item->publicId,
            $item->slug,
            $item->status,
            ProductCategoryResponse::of($item->mainCategory),
            $item->variantCount,
            null === $item->image ? null : ImageViewResponse::of($item->image),
            $item->updatedAt->format(\DATE_ATOM),
            $item->brand,
            $item->publishedAt?->format(\DATE_ATOM),
            BackofficePriceRangeResponse::ofNullable($item->price),
            $item->purchasable,
            BackofficeRatingResponse::ofNullable($item->rating),
        );
    }
}
