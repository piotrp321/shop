<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Command\StockView;

final readonly class StockStateResponse
{
    public function __construct(
        public string $variantId,
        public int $physical,
        public int $reserved,
        public int $available,
        public string $level,
        public ?int $version,
        public ?string $updatedAt,
        public ?WarehouseStockResponse $warehouse,
    ) {
    }

    public static function of(StockView $stock): self
    {
        return new self(
            $stock->variantId,
            $stock->physical,
            $stock->reserved,
            $stock->available,
            $stock->level,
            $stock->version,
            $stock->updatedAt?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            null === $stock->warehouse ? null : WarehouseStockResponse::of($stock->warehouse),
        );
    }
}
