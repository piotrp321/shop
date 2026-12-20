<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Port\SalesRankingItem;

final readonly class SalesRankingItemResponse
{
    public function __construct(
        public string $id,
        public ?string $name,
        public int $quantity,
        public int $net,
        public int $gross,
    ) {
    }

    public static function of(SalesRankingItem $item): self
    {
        return new self($item->id, $item->name, $item->quantity, $item->net, $item->gross);
    }
}
