<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http;

use App\Pricing\Application\Query\PriceHistoryItem;

final readonly class PriceHistoryItemResponse
{
    public function __construct(
        public string $changedAt,
        public string $currency,
        public int $gross,
        public int $net,
        public int $vat,
        public int $vatRate,
        public string $taxClass,
        public string $source,
        public ?string $actorName,
    ) {
    }

    public static function of(PriceHistoryItem $item): self
    {
        return new self(
            $item->changedAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            $item->currency,
            $item->gross,
            $item->net,
            $item->vat,
            $item->vatRate,
            $item->taxClass,
            $item->source,
            $item->actorName,
        );
    }
}
