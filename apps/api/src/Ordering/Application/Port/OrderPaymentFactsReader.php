<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Domain\OrderId;

/**
 * Reads the facts of one order for a payment without its lines, history and deliveries, and without a lock: the
 * confirmation page asks for the status of a payment every few seconds.
 */
interface OrderPaymentFactsReader
{
    public function find(OrderId $orderId): ?OrderPaymentFacts;
}
