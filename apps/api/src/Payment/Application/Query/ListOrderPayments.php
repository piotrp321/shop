<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

/**
 * The payments of an order for its details in the panel, newest first, at most MAX_PAYMENTS (an order has a few).
 * An unknown order has none.
 */
final readonly class ListOrderPayments
{
    public const int MAX_PAYMENTS = 100;

    public function __construct(public string $orderId)
    {
    }
}
