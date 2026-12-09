<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

/**
 * The orders of Ordering, read as committed (under the lock of the order the answer is current).
 */
interface InvoicedOrders
{
    public function get(string $orderId): ?InvoicedOrder;
}
