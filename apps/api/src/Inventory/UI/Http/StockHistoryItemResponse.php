<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockHistoryItem;

final readonly class StockHistoryItemResponse
{
    public function __construct(
        public string $occurredAt,
        public string $type,
        public int $physicalDelta,
        public int $reservedDelta,
        public int $physicalAfter,
        public int $reservedAfter,
        public ?string $reason,
        public ?string $note,
        public ?string $reference,
        public string $source,
        public ?string $actorName,
        public ?WarehouseRefResponse $warehouse,
    ) {
    }

    public static function of(StockHistoryItem $item): self
    {
        return new self(
            $item->occurredAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            $item->type,
            $item->physicalDelta,
            $item->reservedDelta,
            $item->physicalAfter,
            $item->reservedAfter,
            $item->reason,
            $item->note,
            $item->reference,
            $item->source,
            $item->actorName,
            null === $item->warehouse ? null : WarehouseRefResponse::of($item->warehouse),
        );
    }
}
