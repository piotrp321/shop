<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

/**
 * One point by its id, for the placement of an order (null: no such point).
 */
final readonly class GetPickupPoint
{
    public function __construct(public string $id)
    {
    }
}
