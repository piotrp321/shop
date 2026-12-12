<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * When a transfer reached a status and who made it; the actor is null for the demo data.
 */
final readonly class StockTransferStepView
{
    public function __construct(
        public \DateTimeImmutable $at,
        public ?string $actorName,
    ) {
    }
}
