<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Pricing\Application\Query\PromotionListItem;

final readonly class PromotionListItemResponse
{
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
    ) {
    }

    public static function of(PromotionListItem $promotion): self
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
            self::moment($promotion->startsAt),
            self::moment($promotion->endsAt),
            $promotion->status->value,
            $promotion->variantCount,
            $promotion->version,
        );
    }

    /**
     * A moment of a response: RFC 3339 in UTC.
     */
    public static function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
