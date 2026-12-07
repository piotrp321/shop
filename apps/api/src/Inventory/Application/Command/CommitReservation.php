<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

/**
 * Takes the reserved units of an active reservation off the shelf (the order was shipped), exactly as the picking
 * plan says (docs/features/warehouses/spec.md, R6). Idempotent: a committed reservation stays as it is, whatever the plan.
 */
final readonly class CommitReservation
{
    /**
     * @param list<PickedUnits> $picking the units of every line of the reservation, by warehouse
     */
    public function __construct(
        public string $reservationKey,
        public array $picking,
    ) {
    }
}
