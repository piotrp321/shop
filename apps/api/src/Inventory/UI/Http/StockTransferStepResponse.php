<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockTransferStepView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'When a transfer reached a status and who made it.', required: ['at', 'actorName'])]
final readonly class StockTransferStepResponse
{
    public function __construct(
        #[OA\Property(description: 'RFC 3339, UTC.', example: '2026-12-11T12:30:00+00:00')]
        public string $at,
        #[OA\Property(description: 'The staff member; null for the demo data.', nullable: true, example: 'Anna Admin')]
        public ?string $actorName,
    ) {
    }

    public static function of(?StockTransferStepView $step): ?self
    {
        return null === $step ? null : new self($step->at->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM), $step->actorName);
    }
}
