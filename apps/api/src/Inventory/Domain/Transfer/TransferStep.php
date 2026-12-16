<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

/**
 * When a transfer reached a status and who made it reach it; the actor is null for the demo data.
 */
final readonly class TransferStep
{
    public function __construct(
        public \DateTimeImmutable $at,
        public ?string $actorName,
    ) {
    }
}
