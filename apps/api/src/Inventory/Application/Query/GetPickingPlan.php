<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * Which warehouses the lines of an active reservation would leave if it were committed now
 * (docs/features/warehouses/spec.md, R5).
 */
final readonly class GetPickingPlan
{
    public function __construct(public string $reservationKey)
    {
    }
}
