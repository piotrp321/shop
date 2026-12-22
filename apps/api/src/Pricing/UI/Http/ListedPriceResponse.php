<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http;

use App\Pricing\Application\Query\ListedPrice;

final readonly class ListedPriceResponse
{
    public function __construct(
        public int $gross,
        public int $net,
        public int $vat,
        public int $vatRate,
        public string $currency,
        public int $version,
        public string $updatedAt,
        public bool $vatRateOutdated,
    ) {
    }

    public static function of(ListedPrice $price): self
    {
        return new self(
            $price->gross,
            $price->net,
            $price->vat,
            $price->vatRate,
            $price->currency,
            $price->version,
            $price->updatedAt->format(\DATE_ATOM),
            $price->vatRateOutdated,
        );
    }
}
