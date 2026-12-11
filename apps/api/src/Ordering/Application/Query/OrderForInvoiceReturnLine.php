<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The pieces of a line of the order that a return brought back and their gross (its share of the refund).
 */
final readonly class OrderForInvoiceReturnLine
{
    public function __construct(public int $quantity, public int $gross)
    {
    }
}
