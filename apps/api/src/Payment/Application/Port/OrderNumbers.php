<?php

declare(strict_types=1);

namespace App\Payment\Application\Port;

use App\Payment\Domain\OrderId;

/**
 * The numbers of the orders of payments, from the module that owns the orders.
 */
interface OrderNumbers
{
    /**
     * @param list<OrderId> $orderIds at most 100
     *
     * @return array<string, string> the number of each known order by its id; an unknown order is left out
     */
    public function numbersOf(array $orderIds): array;
}
