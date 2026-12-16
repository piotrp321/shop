<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockTransferDetail;
use App\Inventory\Application\Query\StockTransferLineView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A stock transfer with its lines and steps.', required: ['transferId', 'number', 'status', 'source', 'destination', 'lineCount', 'totalQuantity', 'created', 'note', 'version', 'dispatched', 'received', 'cancelled', 'lines'])]
final readonly class StockTransferResponse
{
    /**
     * @param list<StockTransferLineResponse> $lines
     */
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $transferId,
        #[OA\Property(example: 'MM-000123')]
        public string $number,
        #[OA\Property(enum: StockTransferListQuery::STATUSES, example: 'in_transit')]
        public string $status,
        #[OA\Property(ref: new Model(type: WarehouseRefResponse::class))]
        public WarehouseRefResponse $source,
        #[OA\Property(ref: new Model(type: WarehouseRefResponse::class))]
        public WarehouseRefResponse $destination,
        public int $lineCount,
        public int $totalQuantity,
        #[OA\Property(ref: new Model(type: StockTransferStepResponse::class))]
        public StockTransferStepResponse $created,
        #[OA\Property(nullable: true)]
        public ?string $note,
        #[OA\Property(description: 'Sent back with a status change.', example: 1)]
        public int $version,
        #[OA\Property(nullable: true, oneOf: [new OA\Schema(ref: new Model(type: StockTransferStepResponse::class))])]
        public ?StockTransferStepResponse $dispatched,
        #[OA\Property(nullable: true, oneOf: [new OA\Schema(ref: new Model(type: StockTransferStepResponse::class))])]
        public ?StockTransferStepResponse $received,
        #[OA\Property(nullable: true, oneOf: [new OA\Schema(ref: new Model(type: StockTransferStepResponse::class))])]
        public ?StockTransferStepResponse $cancelled,
        #[OA\Property(description: 'By SKU.', type: 'array', items: new OA\Items(ref: new Model(type: StockTransferLineResponse::class)))]
        public array $lines,
    ) {
    }

    public static function of(StockTransferDetail $transfer): self
    {
        $summary = StockTransferSummaryResponse::of($transfer->summary);

        return new self(
            $summary->transferId,
            $summary->number,
            $summary->status,
            $summary->source,
            $summary->destination,
            $summary->lineCount,
            $summary->totalQuantity,
            $summary->created,
            $transfer->note,
            $transfer->version,
            StockTransferStepResponse::of($transfer->dispatched),
            StockTransferStepResponse::of($transfer->received),
            StockTransferStepResponse::of($transfer->cancelled),
            array_map(static fn (StockTransferLineView $line): StockTransferLineResponse => StockTransferLineResponse::of($line), $transfer->lines),
        );
    }
}
