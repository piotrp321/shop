<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The internal notes of an order in the order they were added (docs/features/admin-tools/spec.md, N5), for the
 * timeline of the panel; an unknown order has none. At most OrderNote::MAX_PER_ORDER rows.
 */
final readonly class ListOrderNotes
{
    public function __construct(public string $orderId)
    {
    }
}
