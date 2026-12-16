<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Port\SalesRankingItem;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A product or a category of a ranking with what it sold in the period, amounts in grosze.', required: ['id', 'name', 'quantity', 'net', 'gross'])]
final readonly class SalesRankingItemResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(description: 'The current name; null for one the catalog no longer has.', nullable: true)]
        public ?string $name,
        #[OA\Property(minimum: 0)]
        public int $quantity,
        #[OA\Property(minimum: 0)]
        public int $net,
        #[OA\Property(minimum: 0)]
        public int $gross,
    ) {
    }

    public static function of(SalesRankingItem $item): self
    {
        return new self($item->id, $item->name, $item->quantity, $item->net, $item->gross);
    }
}
