<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\DiscountCode;

use App\Pricing\Application\Query\DiscountCodeView;
use App\Pricing\UI\Http\Promotion\PromotionListItemResponse;

final readonly class DiscountCodeResponse
{
    public function __construct(
        public string $id,
        public string $code,
        public string $kind,
        public int $value,
        public ?int $minimumOrderGross,
        public string $startsAt,
        public ?string $endsAt,
        public ?int $usageLimit,
        public int $activeUses,
        public bool $enabled,
        public string $status,
        public int $version,
        public bool $combinesWithCatalog,
        public bool $combinesWithCart,
        public bool $combinesWithFreeDelivery,
    ) {
    }

    public static function of(DiscountCodeView $code): self
    {
        return new self(
            $code->id,
            $code->code,
            $code->kind->value,
            $code->value,
            $code->minimumOrderGross,
            PromotionListItemResponse::moment($code->startsAt),
            null === $code->endsAt ? null : PromotionListItemResponse::moment($code->endsAt),
            $code->usageLimit,
            $code->activeUses,
            $code->enabled,
            $code->status->value,
            $code->version,
            $code->combinesWithCatalog,
            $code->combinesWithCart,
            $code->combinesWithFreeDelivery,
        );
    }
}
