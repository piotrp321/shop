<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\ListedStock;

final readonly class ListedStockResponse
{
    public function __construct(
        public int $physical,
        public int $reserved,
        public int $available,
        public string $level,
        public int $version,
        public string $updatedAt,
    ) {
    }

    public static function of(ListedStock $stock): self
    {
        return new self(
            $stock->physical,
            $stock->reserved,
            $stock->available,
            $stock->level,
            $stock->version,
            $stock->updatedAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
        );
    }
}
