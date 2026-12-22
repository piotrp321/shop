<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Pricing\Application\Query\PromotionDetails;

final readonly class PromotionResponse
{
    /**
     * @param list<PromotionVariantResponse> $variants
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public string $benefitKind,
        public ?int $benefitValue,
        public ?string $categoryId,
        public ?string $categoryName,
        public ?int $minimumOrderGross,
        public bool $combinesWithCatalog,
        public bool $combinesWithCart,
        public bool $combinesWithCode,
        public bool $combinesWithFreeDelivery,
        public string $startsAt,
        public string $endsAt,
        public string $status,
        public int $variantCount,
        public int $version,
        public string $updatedAt,
        public ?string $updatedByName,
        public array $variants,
    ) {
    }

    public static function of(PromotionDetails $promotion): self
    {
        return new self(
            $promotion->id,
            $promotion->name,
            $promotion->terms->type,
            $promotion->terms->benefitKind,
            $promotion->terms->benefitValue,
            $promotion->terms->categoryId,
            $promotion->terms->categoryName,
            $promotion->terms->minimumOrderGross,
            $promotion->terms->combinesWithCatalog,
            $promotion->terms->combinesWithCart,
            $promotion->terms->combinesWithCode,
            $promotion->terms->combinesWithFreeDelivery,
            PromotionListItemResponse::moment($promotion->startsAt),
            PromotionListItemResponse::moment($promotion->endsAt),
            $promotion->status->value,
            $promotion->variantCount,
            $promotion->version,
            PromotionListItemResponse::moment($promotion->updatedAt),
            $promotion->updatedByName,
            array_map(PromotionVariantResponse::of(...), $promotion->variants),
        );
    }
}
