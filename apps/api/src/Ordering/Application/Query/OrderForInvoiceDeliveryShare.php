<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The part of the delivery at one rate, by the shares of the goods.
 */
final readonly class OrderForInvoiceDeliveryShare
{
    public function __construct(public int $vatRateBp, public int $gross)
    {
    }
}
