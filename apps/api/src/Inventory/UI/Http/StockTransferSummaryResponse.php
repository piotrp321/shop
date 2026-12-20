<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockTransferSummary;

final readonly class StockTransferSummaryResponse
{
    public function __construct(
        public string $transferId,
        public string $number,
        public string $status,
        public WarehouseRefResponse $source,
        public WarehouseRefResponse $destination,
        public int $lineCount,
        public int $totalQuantity,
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
