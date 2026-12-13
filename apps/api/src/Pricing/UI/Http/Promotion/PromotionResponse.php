<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Pricing\Application\Query\PromotionDetails;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A promotion with its variants. Times in UTC (RFC 3339), whole seconds; the period is [startsAt, endsAt).', required: ['id', 'name', 'type', 'benefitKind', 'benefitValue', 'categoryId', 'categoryName', 'minimumOrderGross', 'combinesWithCatalog', 'combinesWithCart', 'combinesWithCode', 'combinesWithFreeDelivery', 'startsAt', 'endsAt', 'status', 'variantCount', 'version', 'updatedAt', 'updatedByName', 'variants'])]
final readonly class PromotionResponse
{
    /**
     * @param list<PromotionVariantResponse> $variants
     */
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(example: 'Jesień w górach')]
        public string $name,
        #[OA\Property(enum: ['catalog', 'cart'])]
        public string $type,
        #[OA\Property(enum: ['percent', 'amount', 'free_delivery'])]
        public string $benefitKind,
        #[OA\Property(description: 'The percent, the amount in grosze, null for the free delivery.', nullable: true, example: 20)]
        public ?int $benefitValue,
        #[OA\Property(description: 'The category of a catalog promotion of a category.', format: 'uuid', nullable: true)]
        public ?string $categoryId,
        #[OA\Property(description: 'The name of the category; null without a category or when it no longer exists.', nullable: true)]
        public ?string $categoryName,
        #[OA\Property(description: 'The minimum gross value of the goods of a cart promotion, in grosze.', nullable: true)]
        public ?int $minimumOrderGross,
        public bool $combinesWithCatalog,
        public bool $combinesWithCart,
        public bool $combinesWithCode,
        public bool $combinesWithFreeDelivery,
        #[OA\Property(format: 'date-time', example: '2026-11-10T23:00:00+00:00')]
        public string $startsAt,
        #[OA\Property(format: 'date-time', example: '2026-11-20T23:00:00+00:00')]
        public string $endsAt,
        #[OA\Property(description: 'From the time of the server: planned before the start, active until before the end, ended after.', enum: ['planned', 'active', 'ended'])]
        public string $status,
        #[OA\Property(example: 2)]
        public int $variantCount,
        #[OA\Property(description: 'Version of the promotion, for the optimistic locking of changes.', example: 1)]
        public int $version,
        #[OA\Property(format: 'date-time', description: 'When the promotion was planned or last changed.', example: '2026-11-07T12:30:00+00:00')]
        public string $updatedAt,
        #[OA\Property(description: 'The staff member of the last change; null for the demo data.', nullable: true, example: 'ola.marketing')]
        public ?string $updatedByName,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: PromotionVariantResponse::class)))]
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
