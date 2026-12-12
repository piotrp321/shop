<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockTransferPage;
use App\Inventory\Application\Query\StockTransferSummary;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A page of stock transfers, newest first.', required: ['items', 'next'])]
final readonly class StockTransferListResponse
{
    /**
     * @param list<StockTransferSummaryResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: StockTransferSummaryResponse::class)))]
        public array $items,
        #[OA\Property(description: 'The `after` of the next page; null on the last page.', nullable: true, example: '123')]
        public ?string $next,
    ) {
    }

    public static function of(StockTransferPage $page): self
    {
        return new self(array_map(static fn (StockTransferSummary $transfer): StockTransferSummaryResponse => StockTransferSummaryResponse::of($transfer), $page->items), $page->next);
    }
}
