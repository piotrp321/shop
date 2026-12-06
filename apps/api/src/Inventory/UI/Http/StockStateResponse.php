<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Command\StockView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The stock of a product variant after a receipt or a correction, in whole units; all computed by the API.', required: ['variantId', 'physical', 'reserved', 'available', 'level', 'version', 'updatedAt', 'warehouse'])]
final readonly class StockStateResponse
{
    public function __construct(
        #[OA\Property(description: 'Variant id (UUID).', format: 'uuid')]
        public string $variantId,
        #[OA\Property(description: 'Units on the shelf.', example: 12)]
        public int $physical,
        #[OA\Property(description: 'Units promised to active reservations.', example: 2)]
        public int $reserved,
        #[OA\Property(description: 'Physical minus reserved.', example: 10)]
        public int $available,
        #[OA\Property(description: 'Availability level shown in the store.', enum: ['in_stock', 'low_stock', 'out_of_stock'], example: 'in_stock')]
        public string $level,
        #[OA\Property(description: 'Version of the stock, to send with a correction; null when the variant has no stock record.', nullable: true, example: 3)]
        public ?int $version,
        #[OA\Property(description: 'When the stock last changed (RFC 3339, UTC); null when the variant has no stock record.', nullable: true, example: '2026-11-02T12:30:00+00:00')]
        public ?string $updatedAt,
        #[OA\Property(description: 'The units of the variant in the warehouse of the receipt or the correction.', nullable: true, oneOf: [new OA\Schema(ref: new Model(type: WarehouseStockResponse::class))])]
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
