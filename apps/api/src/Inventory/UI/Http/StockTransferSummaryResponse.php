<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockTransferSummary;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A stock transfer on the list.', required: ['transferId', 'number', 'status', 'source', 'destination', 'lineCount', 'totalQuantity', 'created'])]
final readonly class StockTransferSummaryResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $transferId,
        #[OA\Property(description: 'The number staff reads, also the reference of the stock movements.', example: 'MM-000123')]
        public string $number,
        #[OA\Property(enum: StockTransferListQuery::STATUSES, example: 'in_transit')]
        public string $status,
        #[OA\Property(ref: new Model(type: WarehouseRefResponse::class))]
        public WarehouseRefResponse $source,
        #[OA\Property(ref: new Model(type: WarehouseRefResponse::class))]
        public WarehouseRefResponse $destination,
        #[OA\Property(example: 3)]
        public int $lineCount,
        #[OA\Property(description: 'Units of all lines.', example: 40)]
        public int $totalQuantity,
        #[OA\Property(ref: new Model(type: StockTransferStepResponse::class))]
        public StockTransferStepResponse $created,
    ) {
    }

    public static function of(StockTransferSummary $transfer): self
    {
        return new self(
            $transfer->id,
            $transfer->number,
            $transfer->status,
            WarehouseRefResponse::of($transfer->source),
            WarehouseRefResponse::of($transfer->destination),
            $transfer->lineCount,
            $transfer->totalQuantity,
            new StockTransferStepResponse($transfer->createdAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM), $transfer->createdBy),
        );
    }
}
