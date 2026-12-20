<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockTransferDetail;
use App\Inventory\Application\Query\StockTransferLineView;

final readonly class StockTransferResponse
{
    /**
     * @param list<StockTransferLineResponse> $lines
     */
    public function __construct(
        public string $transferId,
        public string $number,
        public string $status,
        public WarehouseRefResponse $source,
        public WarehouseRefResponse $destination,
        public int $lineCount,
        public int $totalQuantity,
        public StockTransferStepResponse $created,
        public ?string $note,
        public int $version,
        public ?StockTransferStepResponse $dispatched,
        public ?StockTransferStepResponse $received,
        public ?StockTransferStepResponse $cancelled,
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
